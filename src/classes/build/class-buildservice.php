<?php
/**
 * Coordinates a multi-page static build independently of its caller.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Source\DocsPostType;
use Staticberg\Source\SourceException;
use Staticberg\Source\SourceFilesystem;
use Staticberg\Traits\Singleton;

/**
 * Renders published pages and posts, copies required local assets, and writes static output.
 */
final class BuildService {
	use Singleton;

	/** Number of published objects fetched per route-discovery query. */
	private const ROUTE_BATCH_SIZE = 100;

	/**
	 * Failure codes that concern one page, so the build carries on to report every such page together.
	 */
	private const PAGE_FAILURES = array( 'render_request_failed', 'unexpected_status', 'unsupported_content_type', 'response_too_large', 'empty_response', 'invalid_html', 'invalid_xml' );

	/**
	 * Checks links across one build, so its rewrite-prefix cache spans all pages.
	 *
	 * @var RouteLinkDiagnostics|null
	 */
	private ?RouteLinkDiagnostics $link_diagnostics = null;

	/**
	 * Builds published routes and their local assets into a new output directory, in one process.
	 *
	 * @param string      $destination_url Published destination URL, optionally with a path prefix.
	 * @param string      $output_dir      Directory to create for the generated site; it must not exist.
	 * @param string|null $request_url     Optional reachable endpoint for the WordPress HTTP renderer.
	 * @return array{output_directory: string, asset_count: int, route_count: int, routes: list<string>, warnings: list<array{code: string, route: string, target?: string}>} Build summary.
	 * @throws RenderException When rendering, collection, rewriting, or output writing fails.
	 */
	public function build( string $destination_url, string $output_dir, ?string $request_url = null ): array {
		$state = $this->start( $destination_url, $output_dir, $request_url );
		try {
			while ( ! $state->is_done() ) {
				$this->advance( $state );
			}
			if ( array() !== $state->failures ) {
				throw $this->describe_failures( $state );
			}
		} catch ( \Throwable $exception ) {
			try {
				SourceFilesystem::remove_tree( $output_dir );
			} catch ( SourceException $cleanup ) {
				// A partial tree left at the requested path could be mistaken for a complete site, so that outranks the original failure, which stays chained.
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text CLI diagnostic; the admin never renders exception text.
				throw new RenderException( 'output_io_failed', 'The build failed, and its partial output could not be removed: ' . $cleanup->getMessage(), $exception );
			}
			throw $exception;
		}

		return $this->summarize( $state );
	}

	/**
	 * Checks the output of a finished build for broken links, missing files, and leftover addresses of this site.
	 *
	 * For one-process callers; a background build drives {@see OutputValidator} a few files at a time instead.
	 *
	 * @param string      $output_dir      Directory a build produced.
	 * @param string      $destination_url Public URL the site is built for.
	 * @param string|null $request_url     The endpoint the build was given, if any.
	 * @return list<array{code: string, path: string, target: string}> Findings; a non-empty list means the output must not be published.
	 * @throws RenderException When the destination or output cannot be checked at all.
	 */
	public function validate( string $output_dir, string $destination_url, ?string $request_url = null ): array {
		// The endpoint the renderer fetched from may be a container alias, which must not appear in the output either.
		$authoring = OutputValidator::origins( array( home_url( '/' ), Renderer::get_instance()->get_request_url( $request_url ) ) );

		return ( new OutputValidator() )->validate( $output_dir, $destination_url, $authoring );
	}

	/**
	 * Creates the output directory and the state of a build that has not rendered anything yet.
	 *
	 * @param string      $destination_url Published destination URL, optionally with a path prefix.
	 * @param string      $output_dir      Directory to create for the generated site; it must not exist.
	 * @param string|null $request_url     Optional reachable endpoint for the WordPress HTTP renderer.
	 * @return BuildState State to pass to {@see self::advance()} until it is done.
	 * @throws RenderException With `invalid_output_path` when the directory cannot be created, or `search_indexer_unavailable`.
	 */
	public function start( string $destination_url, string $output_dir, ?string $request_url = null ): BuildState {
		// Checked before anything is rendered: a site with search must not be built without it.
		$search = SiteSearch::is_enabled();
		if ( $search ) {
			( new SearchIndexer() )->binary();
		}
		if ( file_exists( $output_dir ) || ! wp_mkdir_p( dirname( $output_dir ) ) ) {
			throw new RenderException( 'invalid_output_path', 'The build output path must be a new writable directory.' );
		}
		// Exclusive directory creation prevents concurrent builds from sharing one output tree.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Atomic creation of a private build directory prevents concurrent output collisions.
		if ( ! mkdir( $output_dir, 0755 ) ) {
			throw new RenderException( 'invalid_output_path', 'The build output path must be a new writable directory.' );
		}

		$state                  = new BuildState();
		$state->destination_url = $destination_url;
		$state->output_dir      = $output_dir;
		$state->request_url     = Renderer::get_instance()->get_request_url( $request_url );
		$state->search          = $search;

		return $state;
	}

	/**
	 * Does one bounded unit of work: one discovery query, one page, or one asset.
	 *
	 * Every unit can be repeated, so a unit that a killed process left half done is safe to run again from
	 * the state saved before it. A page or asset that fails is recorded in the state and the build goes on.
	 *
	 * @param BuildState $state State to move forward.
	 * @throws RenderException When the build cannot continue at all.
	 */
	public function advance( BuildState $state ): void {
		// Routes and links are resolved as a visitor sees them, whoever runs the build.
		$user_id = get_current_user_id();
		wp_set_current_user( 0 );
		try {
			match ( $state->phase ) {
				'discover' => $this->discover_next( $state ),
				'feeds'    => $this->check_next_feed( $state ),
				'render'   => $this->render_next( $state ),
				default    => null,
			};
		} catch ( SourceException $exception ) {
			// Output writes go through SourceFilesystem; keep its message, which names the path that failed.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text CLI diagnostic; the admin never renders exception text.
			throw new RenderException( 'output_io_failed', $exception->getMessage(), $exception );
		} catch ( RenderException $exception ) {
			throw $exception;
		} catch ( \Throwable $exception ) {
			// Preserve the internal cause; it is not rendered to a user here.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the internal cause for diagnostics; it is not displayed to users.
			throw new RenderException( 'build_failed', 'The static site build failed.', $exception );
		} finally {
			wp_set_current_user( $user_id );
		}
	}

	/**
	 * Summarizes a finished build.
	 *
	 * @param BuildState $state Finished state.
	 * @return array{output_directory: string, asset_count: int, route_count: int, routes: list<string>, warnings: list<array{code: string, route: string, target?: string}>} Build summary.
	 */
	public function summarize( BuildState $state ): array {
		return array(
			'output_directory' => $state->output_dir,
			'asset_count'      => count( $state->assets->copied ),
			'route_count'      => count( $state->routes ),
			'routes'           => array_column( $state->routes, 'path' ),
			'warnings'         => $state->warnings,
		);
	}

	/**
	 * Turns recorded failures into the error a one-process build ends with.
	 *
	 * @param BuildState $state State with at least one failure.
	 * @return RenderException Error carrying the first failure's code, naming every failed page and asset.
	 */
	private function describe_failures( BuildState $state ): RenderException {
		$lines        = array();
		$failed_route = null;
		foreach ( $state->failures as $failure ) {
			$lines[] = match ( $failure['code'] ) {
				'unexpected_status'     => sprintf( '%1$s returned HTTP status %2$d.', $failure['target'], $failure['status'] ),
				'render_request_failed' => sprintf( 'The HTTP request for %s failed.', $failure['target'] ),
				default                 => sprintf( '%1$s could not be exported (%2$s); it is used by %3$s.', $failure['target'], $failure['code'], implode( ', ', array_slice( $failure['routes'], 0, 3 ) ) ),
			};
			if ( null === $failed_route && in_array( $failure['code'], array( 'unexpected_status', 'render_request_failed' ), true ) ) {
				$failed_route = array(
					'route'  => $failure['target'],
					'status' => $failure['status'],
				);
			}
		}
		$first = reset( $state->failures );

		return new RenderException( $first['code'], implode( "\n", $lines ), null, $failed_route );
	}

	/**
	 * Fetches one optional feed ahead of rendering, so pages only advertise feeds that will exist.
	 *
	 * @param BuildState $state Build in the `feeds` phase.
	 * @throws RenderException When the request fails for another reason than a missing feed.
	 */
	private function check_next_feed( BuildState $state ): void {
		while ( isset( $state->queue[ $state->next ] ) ) {
			$route = $state->queue[ $state->next++ ];
			if ( empty( $route['feed_alias'] ) ) {
				continue;
			}
			try {
				$state->documents[ $route['url'] ] = Renderer::get_instance()->render_document( $route['url'], $state->request_url );
				$state->feed_aliases[]             = basename( $route['feed_alias'] );
			} catch ( RenderException $exception ) {
				if ( 'unexpected_status' !== $exception->get_error_code() ) {
					$this->record_page_failure( $state, $route, $exception );
					$state->missing_feeds[ $route['url'] ] = true;
					return;
				}
				$state->missing_feeds[ $route['url'] ] = true;
				$state->warnings[]                     = array(
					'code'  => 'optional_route_not_found',
					'route' => $route['path'],
				);
			}
			return;
		}
		$state->phase = 'render';
		$state->next  = 0;
	}

	/**
	 * Copies the next pending asset, or renders the next route, or finishes with the manifest.
	 *
	 * @param BuildState $state Build in the `render` phase.
	 * @throws RenderException When the build cannot continue.
	 */
	private function render_next( BuildState $state ): void {
		// A page's assets are copied before the next page, one request per step.
		if ( $state->assets->has_pending() ) {
			$this->copy_next_asset( $state );
			$state->assets->compact();
			return;
		}
		// Advance through the growing queue by index instead of shifting and reindexing it per route.
		if ( isset( $state->queue[ $state->next ] ) ) {
			$route = $state->queue[ $state->next++ ];
			if ( ! isset( $state->missing_feeds[ $route['url'] ] ) ) {
				try {
					$this->render_route( $state, $route );
				} catch ( RenderException $exception ) {
					$this->record_page_failure( $state, $route, $exception );
				}
			}
			return;
		}

		if ( $state->search && ! $state->indexed ) {
			$this->write_search_index( $state );
			return;
		}

		$manifest = array(
			'formatVersion' => 1,
			// Recorded so a later check of the output needs no address from anywhere else.
			'destination'   => $state->destination_url,
			'routes'        => array_column( $state->routes, 'path' ),
			'assets'        => array_keys( $state->assets->copied ),
			'warnings'      => $state->warnings,
		);
		SourceFilesystem::write_file( trailingslashit( $state->output_dir ) . 'staticberg-manifest.json', (string) wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
		$state->phase = 'done';
	}

	/**
	 * Indexes the finished pages and adds the files the results page needs.
	 *
	 * @param BuildState $state Build whose routes are all written.
	 * @throws RenderException When a file cannot be written or Pagefind fails.
	 */
	private function write_search_index( BuildState $state ): void {
		$output  = trailingslashit( $state->output_dir );
		$indexer = new SearchIndexer();
		foreach ( SiteSearch::ASSET_FILES as $file ) {
			$path = SiteSearch::ASSET_DIRECTORY . '/' . $file;
			SourceFilesystem::write_file( $output . $path, SourceFilesystem::read_file( dirname( __DIR__, 2 ) . '/search/' . $file ) );
			$state->assets->copied[ $path ] = true;
		}
		// Removed first, so repeating a step that was interrupted does not leave parts of two indexes.
		SourceFilesystem::remove_tree( $output . SiteSearch::INDEX_DIRECTORY );
		$indexer->index( $state->output_dir, $indexer->binary() );
		foreach ( array_keys( SourceFilesystem::list_files( $output . SiteSearch::INDEX_DIRECTORY ) ) as $file ) {
			$state->assets->copied[ SiteSearch::INDEX_DIRECTORY . '/' . $file ] = true;
		}
		$state->indexed = true;
	}

	/**
	 * Adds search to one rewritten page: the results page gets its files, content gets indexed.
	 *
	 * @param BuildState           $state Current build.
	 * @param array<string, mixed> $route Route the page is written to.
	 * @param string               $html  Rewritten page, updated.
	 * @throws RenderException When the results page cannot be parsed.
	 */
	private function add_search( BuildState $state, array $route, string &$html ): void {
		$markup = new SearchMarkup();
		if ( ! empty( $route['search_page'] ) ) {
			// Translated for the visitors of the site, not for whoever happens to run the build.
			$switched  = switch_to_locale( get_locale() );
			$container = SearchPage::get_instance()->container();
			if ( $switched ) {
				restore_previous_locale();
			}
			$markup->complete_results_page( $html, $container, rtrim( $state->destination_url, '/' ) . '/' . SiteSearch::ASSET_DIRECTORY, SiteSearch::asset_version() );
			return;
		}
		if ( ! empty( $route['expected_404'] ) ) {
			$markup->exclude( $html );
			return;
		}
		$source = $state->sources[ $route['path'] ] ?? null;
		// Only posts, pages, and documentation: listings and archives repeat their text. The posts page is a listing too.
		if ( 'post' !== ( $source['type'] ?? '' ) || ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_for_posts' ) === $source['id'] ) ) {
			return;
		}
		$markup->mark_content(
			$html,
			trim( html_entity_decode( wp_strip_all_tags( get_the_title( $source['id'] ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ),
			(string) get_post_type( $source['id'] ),
			'' === trim( (string) get_post_field( 'post_content', $source['id'] ) )
		);
	}

	/**
	 * Records a page that could not be built, or rethrows an error that concerns the whole build.
	 *
	 * @param BuildState           $state     Current build.
	 * @param array<string, mixed> $route     Route that failed.
	 * @param RenderException      $exception Why it failed.
	 * @throws RenderException When the failure is not about this page alone.
	 */
	private function record_page_failure( BuildState $state, array $route, RenderException $exception ): void {
		if ( ! in_array( $exception->get_error_code(), self::PAGE_FAILURES, true ) ) {
			throw $exception;
		}
		$failed = $exception->get_failed_route();
		$state->add_failure( $exception->get_error_code(), $failed['route'] ?? $route['path'], $route['path'], $failed['status'] ?? 0 );
	}

	/**
	 * Copies one asset and records what could not be copied.
	 *
	 * @param BuildState $state Current build.
	 * @throws RenderException When asset collection cannot run at all.
	 */
	private function copy_next_asset( BuildState $state ): void {
		$written = array_fill_keys( array_column( $state->routes, 'path' ), true );
		$failure = AssetCollector::get_instance()->copy_next( $state->assets, home_url( '/' ), $state->output_dir, $state->request_url, $state->destination_url, $written );
		if ( null === $failure ) {
			return;
		}
		if ( $failure['optional'] ) {
			// Reported once, on the first page that names it.
			$state->warnings[] = array(
				'code'   => 'unavailable_script_asset',
				'route'  => $failure['page'],
				'target' => $failure['target'],
			);
			return;
		}
		$state->add_failure( $failure['code'], $failure['target'], $failure['page'] );
	}

	/**
	 * Renders, rewrites, and writes one route, queueing the assets it references.
	 *
	 * @param BuildState           $state Current build.
	 * @param array<string, mixed> $route Route to render.
	 * @throws RenderException When the route cannot be rendered or rewritten.
	 */
	private function render_route( BuildState $state, array $route ): void {
		try {
			$document = $state->documents[ $route['url'] ] ?? Renderer::get_instance()->render_document( $route['fetch_url'] ?? $route['url'], $state->request_url, ! empty( $route['expected_404'] ) );
		} catch ( RenderException $exception ) {
			if ( ! empty( $route['optional'] ) && 'unexpected_status' === $exception->get_error_code() ) {
				$state->warnings[] = array(
					'code'  => 'optional_route_not_found',
					'route' => $route['path'],
				);
				return;
			}
			throw $exception;
		}
		unset( $state->documents[ $route['url'] ] );
		$destination_url = $state->destination_url;
		$html            = $document['body'];
		$is_xml          = str_contains( $document['content_type'], 'xml' );
		if ( str_contains( $document['content_type'], 'html' ) ) {
			// Before the link checks, which would otherwise report the forms that now work.
			if ( $state->search ) {
				( new SearchMarkup() )->point_at_results( $html, home_url( '/' ), SiteSearch::url() );
			}
			array_push( $state->warnings, ...$this->inspect_html( $state, $html, $route['path'] ) );
			AssetCollector::get_instance()->enqueue_html( $state->assets, $html, $route['url'], $route['path'] );
			$html = UrlRewriter::get_instance()->rewrite_html( $html, home_url( '/' ), $destination_url, $route['url'], $state->feed_aliases );
			if ( $state->search ) {
				$this->add_search( $state, $route, $html );
			}
		} else {
			if ( $is_xml ) {
				$filtered = $this->filter_xml( $route, $html, $this->get_planned_paths( $state ) );
				$html     = $filtered['xml'];
				array_push( $state->warnings, ...$filtered['warnings'] );
				// Sitemap indexes discover child routes at render time; enqueue them for the same build pass.
				array_push( $state->queue, ...$filtered['child_routes'] );
			}
			if ( isset( $route['feed_alias'] ) ) {
				AssetCollector::get_instance()->enqueue_xml( $state->assets, $html, $route['url'], $route['path'] );
			}
			$html = $is_xml
				? UrlRewriter::get_instance()->rewrite_xml( $html, home_url( '/' ), $destination_url, $route['url'], $state->feed_aliases )
				: UrlRewriter::get_instance()->rewrite_text( $html, home_url( '/' ), $destination_url );
		}
		SourceFilesystem::write_file( trailingslashit( $state->output_dir ) . $route['path'], $html );
		if ( isset( $route['feed_alias'] ) ) {
			// Some static hosts serve directory indexes as HTML; the explicit XML alias preserves the feed content type.
			SourceFilesystem::write_file( trailingslashit( $state->output_dir ) . $route['feed_alias'], $html );
			$state->routes[] = array(
				'url'  => $route['url'],
				'path' => $route['feed_alias'],
			);
		}
		unset( $route['optional'], $route['expected_404'], $route['fetch_url'] );
		$state->routes[] = $route;
	}

	/**
	 * Creates the route that renders WordPress's 404 template into `404.html`.
	 *
	 * @return array{url: string, path: string, expected_404: true} Route for a URL that cannot exist.
	 */
	private function get_not_found_route(): array {
		// Without rewrite rules any path renders the front page, so ask for a missing post by name to get WordPress's real 404.
		$missing_slug = 'staticberg-static-export-404-' . wp_generate_uuid4();

		return array(
			'url'          => '' === (string) get_option( 'permalink_structure' ) ? home_url( '/?name=' . $missing_slug ) : home_url( '/' . $missing_slug . '/' ),
			'path'         => '404.html',
			'expected_404' => true,
		);
	}

	/**
	 * Reports unsupported features in a rendered page and removes links that cannot work.
	 *
	 * @param BuildState $state      Current build.
	 * @param string     $html       Rendered page HTML; removed links are taken out.
	 * @param string     $route_path Static output path of the page.
	 * @return list<array{code: string, route: string}> Diagnostics for the build manifest.
	 */
	private function inspect_html( BuildState $state, string &$html, string $route_path ): array {
		$warnings = array();
		// Removed first, so what goes with these controls is not also reported as a broken or unsupported link.
		foreach ( ( new ServerControlRemover() )->remove( $html, home_url( '/' ) ) as $code ) {
			$warnings[] = array(
				'code'  => $code,
				'route' => $route_path,
			);
		}
		$this->link_diagnostics ??= new RouteLinkDiagnostics();
		array_push( $warnings, ...$this->link_diagnostics->inspect( $html, $route_path, $this->get_planned_paths( $state ), $state->link_details, $state->search ? SiteSearch::url() : '' ) );
		if ( preg_match( '/(?:\?|&|&amp;)query-[^=&#\s]+-page=/i', $html ) ) {
			$warnings[] = array(
				'code'  => 'unsupported_independent_pagination',
				'route' => $route_path,
			);
		}

		return $warnings;
	}

	/**
	 * Filters a feed or sitemap to entries for exported routes, and finds the child sitemaps a sitemap index lists.
	 *
	 * @param array{url: string, path: string, feed_alias?: string} $route         Route that rendered the XML.
	 * @param string                                                $xml           Rendered XML.
	 * @param string[]                                              $planned_paths Static paths included in this build.
	 * @return array{xml: string, warnings: list<array{code: string, route: string}>, child_routes: list<array{url: string, path: string}>} Filtered XML, diagnostics, and child sitemap routes to enqueue.
	 * @throws RenderException When the XML cannot be parsed.
	 */
	private function filter_xml( array $route, string $xml, array $planned_paths ): array {
		$warnings     = array();
		$child_routes = array();
		$filter       = new XmlRouteFilter();
		if ( isset( $route['feed_alias'] ) ) {
			$feed = $filter->filter_feed( $xml, home_url( '/' ), $planned_paths );
			$xml  = $feed['xml'];
			if ( $feed['removed'] > 0 ) {
				$warnings[] = array(
					'code'  => 'unsupported_feed_entries_filtered',
					'route' => $route['path'],
				);
			}
		}
		if ( str_contains( $route['url'], 'wp-sitemap.xml' ) ) {
			$child_routes = $this->discover_sitemap_children( $xml );
		}
		if ( preg_match( XmlRouteFilter::POST_SITEMAP_PATTERN, $route['url'] ) ) {
			$sitemap = $filter->filter_sitemap( $xml, home_url( '/' ), $planned_paths );
			$xml     = $sitemap['xml'];
			if ( $sitemap['removed'] > 0 ) {
				$warnings[] = array(
					'code'  => 'unsupported_sitemap_urls_filtered',
					'route' => $route['path'],
				);
			}
		}

		return array(
			'xml'          => $xml,
			'warnings'     => $warnings,
			'child_routes' => $child_routes,
		);
	}

	/**
	 * Runs the next part of route discovery: one batch of content or terms, or the final route plan.
	 *
	 * @param BuildState $state Build in the `discover` phase.
	 * @throws RenderException When routes collide or cannot be mapped safely.
	 */
	private function discover_next( BuildState $state ): void {
		match ( $state->discovery_stage ) {
			'content'              => $this->discover_content( $state ),
			'listings'             => $this->discover_listings( $state ),
			'category', 'post_tag' => $this->add_term_archive_routes( $state, $state->discovery_stage ),
			default                => $this->plan_routes( $state ),
		};
	}

	/**
	 * Adds one batch of published page, post, and documentation permalinks.
	 *
	 * @param BuildState $state Current build.
	 * @throws RenderException With `protected_front_page` when the static front page has a password.
	 */
	private function discover_content( BuildState $state ): void {
		if ( 0 === $state->discovery_cursor ) {
			$state->urls[] = home_url( '/' );
			$front_page    = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
			if ( $front_page > 0 ) {
				// Protected pages are not exported, and a static site cannot do without its front page.
				if ( '' !== (string) get_post_field( 'post_password', $front_page ) ) {
					throw new RenderException( 'protected_front_page', 'The front page is password protected, so the site has no home page to publish. Remove its password or choose another front page.' );
				}
				$this->remember_source( $state, home_url( '/' ), 'post', $front_page );
			}
		}
		// Bound each query and retain only permalinks, avoiding one unbounded posts query for large sites.
		$objects = get_posts(
			array(
				'post_type'        => array( 'page', 'post', DocsPostType::NAME ),
				'post_status'      => 'publish',
				'posts_per_page'   => self::ROUTE_BATCH_SIZE,
				'paged'            => $state->discovery_cursor + 1,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'has_password'     => false,
				'suppress_filters' => false,
			)
		);
		foreach ( $objects as $object ) {
			$url           = get_permalink( $object );
			$state->urls[] = $url;
			$this->remember_source( $state, $url, 'post', $object->ID );
		}
		++$state->discovery_cursor;
		if ( count( $objects ) < self::ROUTE_BATCH_SIZE ) {
			$state->discovery_stage  = 'listings';
			$state->discovery_cursor = 0;
		}
	}

	/**
	 * Adds the posts page and the pagination of the main posts listing.
	 *
	 * @param BuildState $state Current build.
	 */
	private function discover_listings( BuildState $state ): void {
		$posts_page = (int) get_option( 'page_for_posts' );
		if ( $posts_page > 0 ) {
			$state->urls[] = get_permalink( $posts_page );
			$this->add_listing_routes( $state, get_permalink( $posts_page ), array() );
		} elseif ( 'posts' === get_option( 'show_on_front' ) ) {
			$this->add_listing_routes( $state, home_url( '/' ), array() );
		}
		$state->discovery_stage = 'category';
	}

	/**
	 * Turns the discovered URLs into the render queue.
	 *
	 * @param BuildState $state Current build.
	 * @throws RenderException When routes collide or cannot be mapped safely.
	 */
	private function plan_routes( BuildState $state ): void {
		$site_url = home_url( '/' );
		$urls     = $state->urls;
		if ( 1 === (int) get_option( 'blog_public' ) && wp_sitemaps_get_server()->sitemaps_enabled() ) {
			$urls[] = home_url( '/wp-sitemap.xml' );
		}
		$urls[] = home_url( '/robots.txt' );

		$routes      = ( new RoutePlanner() )->plan( $site_url, $urls );
		$sitemap_url = home_url( '/wp-sitemap.xml' );
		$robots_url  = home_url( '/robots.txt' );
		foreach ( $routes as &$route ) {
			if ( $route['url'] === $sitemap_url ) {
				$route['optional'] = true;
			}
			// Without its rewrite rule WordPress does not serve /robots.txt, so fetch the query form of the same document.
			if ( $route['url'] === $robots_url && RoutePlanner::needs_robots_query( $site_url, (string) get_option( 'permalink_structure' ) ) ) {
				$route['fetch_url'] = home_url( '/?robots=1' );
			}
		}
		unset( $route );
		$routes = array_merge( $routes, $this->get_feed_routes() );
		if ( $state->search ) {
			foreach ( $routes as $route ) {
				if ( SiteSearch::is_reserved( $route['path'] ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text CLI diagnostic; the admin never renders exception text.
					throw new RenderException( 'search_route_collision', sprintf( 'The page written to %s uses an address that search needs. Change its address, or turn search off.', $route['path'] ) );
				}
			}
			// An empty search renders the theme's search template without naming a term.
			$routes[] = array(
				'url'         => SiteSearch::url(),
				'fetch_url'   => home_url( '/?s=' ),
				'path'        => SiteSearch::ROUTE,
				'search_page' => true,
			);
		}
		$paths = array();
		foreach ( $routes as $route ) {
			if ( isset( $paths[ $route['path'] ] ) ) {
				throw new RenderException( 'route_collision', 'A feed route collides with another static output path.' );
			}
			$paths[ $route['path'] ] = true;
			if ( isset( $route['feed_alias'] ) ) {
				if ( isset( $paths[ $route['feed_alias'] ] ) ) {
					throw new RenderException( 'route_collision', 'A feed XML alias collides with another static output path.' );
				}
				$paths[ $route['feed_alias'] ] = true;
			}
		}

		$sources = array();
		foreach ( $routes as $route ) {
			if ( isset( $state->sources[ $route['url'] ] ) ) {
				$sources[ $route['path'] ] = $state->sources[ $route['url'] ];
			}
		}
		$routes[]       = $this->get_not_found_route();
		$state->sources = $sources;
		$state->queue   = $routes;
		$state->urls    = array();
		$state->phase   = 'feeds';
		$state->next    = 0;
	}

	/**
	 * Remembers what a URL shows, so a problem on its page can point at something to edit.
	 *
	 * @param BuildState $state    Current build.
	 * @param string     $url      Route URL.
	 * @param string     $type     `post` or `term`.
	 * @param int        $id       Post or term ID.
	 * @param string     $taxonomy Taxonomy of a term.
	 */
	private function remember_source( BuildState $state, string $url, string $type, int $id, string $taxonomy = '' ): void {
		$state->sources[ $url ] = array(
			'type' => $type,
			'id'   => $id,
		) + ( '' === $taxonomy ? array() : array( 'taxonomy' => $taxonomy ) );
	}

	/**
	 * Adds valid pagination URLs for a supported posts listing.
	 *
	 * @param BuildState           $state       Current build, whose URLs are added to.
	 * @param string               $archive_url Listing URL.
	 * @param array<string, mixed> $query_args Additional query arguments for the listing query.
	 */
	private function add_listing_routes( BuildState $state, string $archive_url, array $query_args ): void {
		$per_page = (int) get_option( 'posts_per_page', 10 );
		if ( $per_page <= 0 ) {
			return;
		}
		$query = new \WP_Query(
			array_merge(
				$query_args,
				array(
					'post_type'           => 'post',
					'post_status'         => 'publish',
					'posts_per_page'      => $per_page,
					'fields'              => 'ids',
					'no_found_rows'       => false,
					'ignore_sticky_posts' => true,
					// Protected posts are not listed, so they must not add pages of pagination.
					'has_password'        => false,
				)
			)
		);
		for ( $page = 2; $page <= (int) $query->max_num_pages; ++$page ) {
			$state->urls[] = $this->get_pagination_url( $archive_url, $page );
		}
	}

	/**
	 * Discovers one batch of category or tag archives and their in-range pagination.
	 *
	 * @param BuildState $state    Current build.
	 * @param string     $taxonomy Supported taxonomy: category or post_tag.
	 */
	private function add_term_archive_routes( BuildState $state, string $taxonomy ): void {
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'number'     => self::ROUTE_BATCH_SIZE,
				'offset'     => $state->discovery_cursor,
				'orderby'    => 'term_id',
				'order'      => 'ASC',
			)
		);
		$terms = is_wp_error( $terms ) ? array() : $terms;

		foreach ( $terms as $term ) {
			$archive_url = get_term_link( $term );
			if ( is_wp_error( $archive_url ) ) {
				continue;
			}
			$this->add_listing_routes(
				$state,
				$archive_url,
				array(
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Taxonomy filters are needed to count valid archive pagination routes.
					'tax_query' => array(
						array(
							'taxonomy'         => $taxonomy,
							'field'            => 'term_id',
							'terms'            => (int) $term->term_id,
							'include_children' => 'category' === $taxonomy,
							'operator'         => 'IN',
						),
					),
				)
			);
			$state->urls[] = $archive_url;
			$this->remember_source( $state, $archive_url, 'term', (int) $term->term_id, $taxonomy );
		}

		// Keep memory bounded while still discovering empty terms and every later batch.
		$state->discovery_cursor += count( $terms );
		if ( count( $terms ) < self::ROUTE_BATCH_SIZE ) {
			$state->discovery_stage  = 'category' === $taxonomy ? 'post_tag' : 'plan';
			$state->discovery_cursor = 0;
		}
	}

	/**
	 * Builds a pagination URL using the site's configured permalink style.
	 *
	 * @param string $archive_url Listing base URL.
	 * @param int    $page        One-based page number.
	 * @return string Pagination route URL.
	 */
	private function get_pagination_url( string $archive_url, int $page ): string {
		if ( '' === (string) get_option( 'permalink_structure' ) ) {
			return add_query_arg( 'paged', $page, $archive_url );
		}

		global $wp_rewrite;
		$pagination_base = is_object( $wp_rewrite ) ? $wp_rewrite->pagination_base : 'page';

		return trailingslashit( untrailingslashit( $archive_url ) . '/' . $pagination_base . '/' . $page );
	}

	/**
	 * Creates routes for WordPress's public post feed formats.
	 *
	 * @return list<array{url: string, path: string, feed_alias: string}> WordPress feed routes and static XML aliases.
	 */
	private function get_feed_routes(): array {
		$routes = array();
		$seen   = array();
		foreach ( RoutePlanner::FEED_ALIASES as $format => $alias ) {
			$url = '' === $format ? get_feed_link() : get_feed_link( $format );
			if ( isset( $seen[ $url ] ) ) {
				continue;
			}
			$seen[ $url ] = true;
			$routes[]     = array(
				'url'        => $url,
				'path'       => '' === $format ? 'feed/index.html' : 'feed/' . $format . '/index.html',
				'feed_alias' => $alias,
				'optional'   => true,
			);
		}

		return $routes;
	}

	/**
	 * Returns the planned output paths from queued and already-rendered routes.
	 *
	 * @param BuildState $state Current build.
	 * @return string[] Unique output paths in stable order.
	 */
	private function get_planned_paths( BuildState $state ): array {
		return array_values( array_unique( array_merge( array_column( $state->queue, 'path' ), array_column( $state->routes, 'path' ) ) ) );
	}

	/**
	 * Keeps supported page/post sitemaps and finds their output routes.
	 *
	 * @param string $xml Rendered sitemap XML; unsupported child entries are removed.
	 * @return list<array{url: string, path: string}> Child sitemap routes.
	 * @throws RenderException When the sitemap index cannot be parsed.
	 */
	private function discover_sitemap_children( string &$xml ): array {
		$index = ( new XmlRouteFilter() )->filter_sitemap_index( $xml );
		$xml   = $index['xml'];

		return empty( $index['urls'] ) ? array() : ( new RoutePlanner() )->plan( home_url( '/' ), $index['urls'] );
	}
}
