<?php
/**
 * Coordinates a multi-page static build independently of its caller.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Traits\Singleton;

/**
 * Renders published pages and posts, copies required local assets, and writes static output.
 */
final class BuildService {
	use Singleton;

	/** Number of published objects fetched per route-discovery query. */
	private const ROUTE_BATCH_SIZE = 100;

	/**
	 * Lazily initialized HTML-link diagnostic service.
	 *
	 * @var RouteLinkDiagnostics|null
	 */
	private ?RouteLinkDiagnostics $link_diagnostics = null;

	/**
	 * Builds published routes and their local assets into a new output directory.
	 *
	 * @param string      $destination_url Published destination URL, optionally with a path prefix.
	 * @param string      $output_dir      Directory to create for the generated site; it must not exist.
	 * @param string|null $request_url     Optional reachable endpoint for the WordPress HTTP renderer.
	 * @return array{output_directory: string, asset_count: int, route_count: int, routes: list<string>, warnings: list<array{code: string, route: string}>} Build summary.
	 * @throws RenderException When rendering, collection, rewriting, or output writing fails.
	 * @throws \Throwable When an unexpected build operation fails.
	 */
	public function build( string $destination_url, string $output_dir, ?string $request_url = null ): array {
		if ( file_exists( $output_dir ) || ! wp_mkdir_p( dirname( $output_dir ) ) ) {
			throw new RenderException( 'invalid_output_path', 'The build output path must be a new writable directory.' );
		}
		// Exclusive directory creation prevents concurrent builds from sharing one output tree.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Atomic creation of a private build directory prevents concurrent output collisions.
		if ( ! mkdir( $output_dir, 0755 ) ) {
			throw new RenderException( 'invalid_output_path', 'The build output path must be a new writable directory.' );
		}

		try {
			$renderer      = Renderer::get_instance();
			$request_url   = $renderer->get_request_url( $request_url );
			$assets        = array();
			$route_queue   = $this->discover_routes();
			$route_queue[] = $this->get_not_found_route();
			$route_index   = 0;
			$routes        = array();
			$warnings      = array();
			$documents     = array();
			$missing_feeds = array();
			$feed_aliases  = array();
			// Preflight optional feeds so rendered pages only advertise aliases that will exist; cache successful responses for the build pass.
			foreach ( $route_queue as $optional_route ) {
				if ( empty( $optional_route['feed_alias'] ) ) {
					continue;
				}
				try {
					$documents[ $optional_route['url'] ] = $renderer->render_document( $optional_route['url'], $request_url );
					$feed_aliases[]                      = basename( $optional_route['feed_alias'] );
				} catch ( RenderException $exception ) {
					if ( 'unexpected_status' !== $exception->get_error_code() ) {
						throw $exception;
					}
					$missing_feeds[ $optional_route['url'] ] = true;
					$warnings[]                              = array(
						'code'  => 'optional_route_not_found',
						'route' => $optional_route['path'],
					);
				}
			}
			// Advance through the growing queue by index instead of shifting and reindexing it per route.
			while ( isset( $route_queue[ $route_index ] ) ) {
				$route = $route_queue[ $route_index++ ];
				if ( isset( $missing_feeds[ $route['url'] ] ) ) {
					continue;
				}
				try {
					$document = $documents[ $route['url'] ] ?? $renderer->render_document( $route['fetch_url'] ?? $route['url'], $request_url, ! empty( $route['expected_404'] ) );
				} catch ( RenderException $exception ) {
					if ( ! empty( $route['optional'] ) && 'unexpected_status' === $exception->get_error_code() ) {
						$warnings[] = array(
							'code'  => 'optional_route_not_found',
							'route' => $route['path'],
						);
						continue;
					}
					throw $exception;
				}
				$html   = $document['body'];
				$is_xml = str_contains( $document['content_type'], 'xml' );
				if ( str_contains( $document['content_type'], 'html' ) ) {
					array_push( $warnings, ...$this->inspect_html( $html, $route['path'], $this->get_planned_paths( $route_queue, $routes ) ) );
					array_push( $assets, ...AssetCollector::get_instance()->collect( $html, home_url( '/' ), $output_dir, $request_url, $route['url'], $destination_url ) );
					$html = UrlRewriter::get_instance()->rewrite_html( $html, home_url( '/' ), $destination_url, $route['url'], $feed_aliases );
				} else {
					if ( $is_xml ) {
						$filtered = $this->filter_xml( $route, $html, $this->get_planned_paths( $route_queue, $routes ) );
						$html     = $filtered['xml'];
						array_push( $warnings, ...$filtered['warnings'] );
						// Sitemap indexes discover child routes at render time; enqueue them for the same build pass.
						array_push( $route_queue, ...$filtered['child_routes'] );
					}
					if ( isset( $route['feed_alias'] ) ) {
						array_push( $assets, ...AssetCollector::get_instance()->collect_xml( $html, home_url( '/' ), $output_dir, $request_url, $route['url'], $destination_url ) );
					}
					$html = $is_xml
						? UrlRewriter::get_instance()->rewrite_xml( $html, home_url( '/' ), $destination_url, $route['url'], $feed_aliases )
						: UrlRewriter::get_instance()->rewrite_text( $html, home_url( '/' ), $destination_url );
				}
				$target = trailingslashit( $output_dir ) . $route['path'];
				if ( ! wp_mkdir_p( dirname( $target ) ) ) {
					throw new RenderException( 'output_io_failed', 'A route output directory could not be created.' );
				}
				// Build output is a private local staging tree; WP_Filesystem would require interactive credentials.
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write to the private build staging directory without interactive WP_Filesystem credentials.
				if ( false === file_put_contents( $target, $html, LOCK_EX ) ) {
					throw new RenderException( 'output_io_failed', 'A rendered route could not be written to static output.' );
				}
				if ( isset( $route['feed_alias'] ) ) {
					// Some static hosts serve directory indexes as HTML; the explicit XML alias preserves the feed content type.
					$alias = trailingslashit( $output_dir ) . $route['feed_alias'];
					// Build output is a private local staging tree; WP_Filesystem would require interactive credentials.
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write the feed alias to the private build output directory.
					if ( false === file_put_contents( $alias, $html, LOCK_EX ) ) {
						throw new RenderException( 'output_io_failed', 'A feed XML alias could not be written to static output.' );
					}
					$routes[] = array(
						'url'  => $route['url'],
						'path' => $route['feed_alias'],
					);
				}
				unset( $route['optional'], $route['expected_404'], $route['fetch_url'] );
				$routes[] = $route;
			}

			$manifest = array(
				'formatVersion' => 1,
				'routes'        => array_column( $routes, 'path' ),
				'assets'        => array_values( array_unique( $assets ) ),
				'warnings'      => $warnings,
			);
			// Build output is a private local staging tree; WP_Filesystem would require interactive credentials.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write the build manifest to the private build output directory.
			if ( false === file_put_contents( trailingslashit( $output_dir ) . 'staticberg-manifest.json', wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ), LOCK_EX ) ) {
				throw new RenderException( 'output_io_failed', 'The route manifest could not be written to static output.' );
			}

			return array(
				'output_directory' => $output_dir,
				'asset_count'      => count( array_unique( $assets ) ),
				'route_count'      => count( $routes ),
				'routes'           => array_column( $routes, 'path' ),
				'warnings'         => $warnings,
			);
		} catch ( \Throwable $exception ) {
			$this->remove_output_directory( $output_dir );
			if ( $exception instanceof RenderException ) {
				throw $exception;
			}
			// Preserve the internal cause; it is not rendered to a user here.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the internal cause for diagnostics; it is not displayed to users.
			throw new RenderException( 'build_failed', 'The static site build failed.', $exception );
		}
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
	 * Reports unsupported features in a rendered page and removes links to unexported posts.
	 *
	 * @param string   $html          Rendered page HTML; links to omitted posts are removed.
	 * @param string   $route_path    Static output path of the page.
	 * @param string[] $planned_paths Static paths included in this build.
	 * @return list<array{code: string, route: string}> Diagnostics for the build manifest.
	 */
	private function inspect_html( string &$html, string $route_path, array $planned_paths ): array {
		$warnings = $this->get_link_diagnostics()->inspect( $html, $route_path, $planned_paths );
		if ( preg_match( '/(?:\?|&|&amp;)query-[^=&#\s]+-page=/i', $html ) ) {
			$warnings[] = array(
				'code'  => 'unsupported_independent_pagination',
				'route' => $route_path,
			);
		}
		if ( preg_match( '/class=["\'][^"\']*post-page-numbers/i', $html ) ) {
			$warnings[] = array(
				'code'  => 'unsupported_multipage_content',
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
		if ( isset( $route['feed_alias'] ) ) {
			$feed = ( new FeedDocumentProcessor() )->process( $xml, home_url( '/' ), $planned_paths );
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
		if ( preg_match( SitemapIndexProcessor::POST_SITEMAP_PATTERN, $route['url'] ) ) {
			$sitemap = ( new SitemapDocumentProcessor() )->process( $xml, home_url( '/' ), $planned_paths );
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
	 * Discovers the homepage and published page/post routes without crawling the site.
	 *
	 * @return list<array{url: string, path: string}> Routes and their static output paths.
	 * @throws RenderException When routes collide or cannot be mapped safely.
	 */
	private function discover_routes(): array {
		$site_url = home_url( '/' );
		$urls     = array( $site_url );
		$page     = 1;
		do {
			// Bound each query and retain only permalinks, avoiding one unbounded posts query for large sites.
			$objects = get_posts(
				array(
					'post_type'        => array( 'page', 'post' ),
					'post_status'      => 'publish',
					'posts_per_page'   => self::ROUTE_BATCH_SIZE,
					'paged'            => $page,
					'orderby'          => 'ID',
					'order'            => 'ASC',
					'has_password'     => false,
					'suppress_filters' => false,
				)
			);
			foreach ( $objects as $object ) {
				$urls[] = get_permalink( $object );
			}
			$batch_count = count( $objects );
			++$page;
		} while ( self::ROUTE_BATCH_SIZE === $batch_count );
		$posts_page = (int) get_option( 'page_for_posts' );
		if ( $posts_page > 0 ) {
			$urls[] = get_permalink( $posts_page );
			$this->add_listing_routes( $urls, get_permalink( $posts_page ), array() );
		} elseif ( 'posts' === get_option( 'show_on_front' ) ) {
			$this->add_listing_routes( $urls, $site_url, array() );
		}
		$this->add_term_archive_routes( $urls, 'category' );
		$this->add_term_archive_routes( $urls, 'post_tag' );
		if ( function_exists( 'wp_sitemaps_get_server' ) && 1 === (int) get_option( 'blog_public' ) ) {
			$sitemap_server = wp_sitemaps_get_server();
			if ( is_object( $sitemap_server ) && method_exists( $sitemap_server, 'sitemaps_enabled' ) && $sitemap_server->sitemaps_enabled() ) {
				$urls[] = home_url( '/wp-sitemap.xml' );
			}
		}
		$urls[] = home_url( '/robots.txt' );

		$routes      = ( new RoutePlanner() )->plan( $site_url, $urls );
		$sitemap_url = home_url( '/wp-sitemap.xml' );
		$robots_url  = home_url( '/robots.txt' );
		foreach ( $routes as &$route ) {
			if ( $route['url'] === $sitemap_url ) {
				$route['optional'] = true;
			}
			// Without rewrite rules WordPress treats /robots.txt as the front page and redirects it, so fetch the query form of the same document.
			if ( $route['url'] === $robots_url && '' === (string) get_option( 'permalink_structure' ) ) {
				$route['fetch_url'] = home_url( '/?robots=1' );
			}
		}
		unset( $route );
		$routes = array_merge( $routes, $this->get_feed_routes() );
		$paths  = array();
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

		return $routes;
	}

	/**
	 * Adds valid pagination URLs for a supported posts listing.
	 *
	 * @param string[]             $urls       Route URL collection, updated in place.
	 * @param string               $archive_url Listing URL.
	 * @param array<string, mixed> $query_args Additional query arguments for the listing query.
	 * @return bool Whether the listing has at least one published post.
	 */
	private function add_listing_routes( array &$urls, string $archive_url, array $query_args ): bool {
		$per_page = (int) get_option( 'posts_per_page', 10 );
		if ( $per_page <= 0 ) {
			return false;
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
				)
			)
		);
		if ( 0 === (int) $query->found_posts ) {
			return false;
		}

		for ( $page = 2; $page <= (int) $query->max_num_pages; ++$page ) {
			$urls[] = $this->get_pagination_url( $archive_url, $page );
		}
		return true;
	}

	/**
	 * Discovers populated category or tag archives and their in-range pagination.
	 *
	 * @param string[] $urls     Route URL collection, updated in place.
	 * @param string   $taxonomy Supported taxonomy: category or post_tag.
	 */
	private function add_term_archive_routes( array &$urls, string $taxonomy ): void {
		$offset = 0;
		do {
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'number'     => self::ROUTE_BATCH_SIZE,
					'offset'     => $offset,
					'orderby'    => 'term_id',
					'order'      => 'ASC',
				)
			);
			if ( is_wp_error( $terms ) ) {
				return;
			}

			foreach ( $terms as $term ) {
				$archive_url = get_term_link( $term );
				if ( is_wp_error( $archive_url ) ) {
					continue;
				}
				$this->add_listing_routes(
					$urls,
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
				$urls[] = $archive_url;
			}

			$batch_count = count( $terms );
			$offset     += $batch_count;
			// Keep memory bounded while still discovering empty terms and every later batch.
		} while ( self::ROUTE_BATCH_SIZE === $batch_count );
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
	 * @param array<int, array{path: string}> $route_queue Routes still queued for rendering.
	 * @param array<int, array{path: string}> $routes Routes already rendered.
	 * @return string[] Unique output paths in stable order.
	 */
	private function get_planned_paths( array $route_queue, array $routes ): array {
		return array_values( array_unique( array_merge( array_column( $route_queue, 'path' ), array_column( $routes, 'path' ) ) ) );
	}

	/**
	 * Lazily creates the diagnostics helper so its rewrite-prefix cache spans all pages in this build.
	 */
	private function get_link_diagnostics(): RouteLinkDiagnostics {
		if ( null === $this->link_diagnostics ) {
			$this->link_diagnostics = new RouteLinkDiagnostics();
		}

		return $this->link_diagnostics;
	}

	/**
	 * Keeps supported page/post sitemaps and finds their output routes.
	 *
	 * @param string $xml Rendered sitemap XML; unsupported child entries are removed.
	 * @return list<array{url: string, path: string}> Child sitemap routes.
	 * @throws RenderException When the sitemap index cannot be parsed.
	 */
	private function discover_sitemap_children( string &$xml ): array {
		$index = ( new SitemapIndexProcessor() )->process( $xml );
		$xml   = $index['xml'];

		return empty( $index['urls'] ) ? array() : ( new RoutePlanner() )->plan( home_url( '/' ), $index['urls'] );
	}

	/**
	 * Removes files created by this failed build.
	 *
	 * @param string $directory Build directory.
	 */
	private function remove_output_directory( string $directory ): void {
		if ( ! is_dir( $directory ) ) {
			return;
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $directory, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $entry ) {
			if ( $entry->isDir() && ! $entry->isLink() ) {
				// Build output contains only files created by this service.
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove a directory created inside this failed build's private output tree.
				rmdir( $entry->getPathname() );
			} else {
				wp_delete_file( $entry->getPathname() );
			}
		}
		// Build output contains only files created by this service.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the private output root created by this failed build.
		rmdir( $directory );
	}
}
