<?php
/**
 * Coordinates a multi-page static build independently of its caller.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Source\SourceException;
use Staticberg\Source\SourceFilesystem;
use Staticberg\Traits\Singleton;

/**
 * Renders published pages and posts, copies required local assets, and writes static output.
 */
final class BuildService {
	use Singleton;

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
			$discovery     = new RouteDiscovery();
			$request_url   = $renderer->get_request_url( $request_url );
			$assets        = array();
			$route_queue   = $discovery->discover();
			$route_queue[] = $discovery->not_found();
			$route_index   = 0;
			$written       = array();
			$warnings      = array();
			$documents     = array();
			$missing_feeds = array();
			$feed_aliases  = array();
			// Output paths of every queued route, kept as a set so each page's link check is a lookup rather than a scan of all routes.
			$planned_paths = array();
			foreach ( $route_queue as $queued ) {
				$planned_paths[ $queued->path ] = true;
			}
			// Preflight optional feeds so rendered pages only advertise aliases that will exist; cache successful responses for the build pass.
			foreach ( $route_queue as $optional_route ) {
				if ( null === $optional_route->feed_alias ) {
					continue;
				}
				try {
					$documents[ $optional_route->url ] = $renderer->render_document( $optional_route->url, $request_url );
					$feed_aliases[]                    = basename( $optional_route->feed_alias );
				} catch ( RenderException $exception ) {
					if ( 'unexpected_status' !== $exception->get_error_code() ) {
						throw $exception;
					}
					$missing_feeds[ $optional_route->url ] = true;
					$warnings[]                            = array(
						'code'  => 'optional_route_not_found',
						'route' => $optional_route->path,
					);
				}
			}
			// Advance through the growing queue by index instead of shifting and reindexing it per route.
			while ( isset( $route_queue[ $route_index ] ) ) {
				$route = $route_queue[ $route_index++ ];
				if ( isset( $missing_feeds[ $route->url ] ) ) {
					continue;
				}
				try {
					$document = $documents[ $route->url ] ?? $renderer->render_document( $route->fetch_url ?? $route->url, $request_url, $route->expected_404 );
				} catch ( RenderException $exception ) {
					if ( $route->optional && 'unexpected_status' === $exception->get_error_code() ) {
						$warnings[] = array(
							'code'  => 'optional_route_not_found',
							'route' => $route->path,
						);
						continue;
					}
					throw $exception;
				}
				$html   = $document['body'];
				$is_xml = str_contains( $document['content_type'], 'xml' );
				if ( str_contains( $document['content_type'], 'html' ) ) {
					array_push( $warnings, ...$this->inspect_html( $html, $route->path, $planned_paths ) );
					array_push( $assets, ...AssetCollector::get_instance()->collect( $html, home_url( '/' ), $output_dir, $request_url, $route->url, $destination_url ) );
					$html = UrlRewriter::get_instance()->rewrite_html( $html, home_url( '/' ), $destination_url, $route->url, $feed_aliases );
				} else {
					if ( $is_xml ) {
						$filtered = $this->filter_xml( $route, $html, $planned_paths );
						$html     = $filtered['xml'];
						array_push( $warnings, ...$filtered['warnings'] );
						// Sitemap indexes discover child routes at render time; enqueue them for the same build pass.
						foreach ( $filtered['child_routes'] as $child_route ) {
							$route_queue[]                       = $child_route;
							$planned_paths[ $child_route->path ] = true;
						}
					}
					if ( null !== $route->feed_alias ) {
						array_push( $assets, ...AssetCollector::get_instance()->collect_xml( $html, home_url( '/' ), $output_dir, $request_url, $route->url, $destination_url ) );
					}
					$html = $is_xml
						? UrlRewriter::get_instance()->rewrite_xml( $html, home_url( '/' ), $destination_url, $route->url, $feed_aliases )
						: UrlRewriter::get_instance()->rewrite_text( $html, home_url( '/' ), $destination_url );
				}
				SourceFilesystem::write_file( trailingslashit( $output_dir ) . $route->path, $html );
				if ( null !== $route->feed_alias ) {
					// Some static hosts serve directory indexes as HTML; the explicit XML alias preserves the feed content type.
					SourceFilesystem::write_file( trailingslashit( $output_dir ) . $route->feed_alias, $html );
					$written[]                           = $route->feed_alias;
					$planned_paths[ $route->feed_alias ] = true;
				}
				$written[] = $route->path;
			}

			$manifest = array(
				'formatVersion' => 1,
				'routes'        => $written,
				'assets'        => array_values( array_unique( $assets ) ),
				'warnings'      => $warnings,
			);
			SourceFilesystem::write_file( trailingslashit( $output_dir ) . 'staticberg-manifest.json', (string) wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );

			return array(
				'output_directory' => $output_dir,
				'asset_count'      => count( array_unique( $assets ) ),
				'route_count'      => count( $written ),
				'routes'           => $written,
				'warnings'         => $warnings,
			);
		} catch ( \Throwable $exception ) {
			try {
				SourceFilesystem::remove_tree( $output_dir );
			} catch ( SourceException $cleanup ) {
				// A partial tree left at the requested path could be mistaken for a complete site, so that outranks the original failure, which stays chained.
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text CLI diagnostic; the admin never renders exception text.
				throw new RenderException( 'output_io_failed', 'The build failed, and its partial output could not be removed: ' . $cleanup->getMessage(), $exception );
			}
			if ( $exception instanceof RenderException ) {
				throw $exception;
			}
			if ( $exception instanceof SourceException ) {
				// Output writes go through SourceFilesystem; keep its message, which names the path that failed.
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text CLI diagnostic; the admin never renders exception text.
				throw new RenderException( 'output_io_failed', $exception->getMessage(), $exception );
			}
			// Preserve the internal cause; it is not rendered to a user here.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the internal cause for diagnostics; it is not displayed to users.
			throw new RenderException( 'build_failed', 'The static site build failed.', $exception );
		}
	}

	/**
	 * Reports unsupported features in a rendered page and removes links to unexported posts.
	 *
	 * @param string              $html          Rendered page HTML; links to omitted posts are removed.
	 * @param string              $route_path    Static output path of the page.
	 * @param array<string, true> $planned_paths Static paths included in this build, as keys.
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
	 * @param Route               $route         Route that rendered the XML.
	 * @param string              $xml           Rendered XML.
	 * @param array<string, true> $planned_paths Static paths included in this build, as keys.
	 * @return array{xml: string, warnings: list<array{code: string, route: string}>, child_routes: list<Route>} Filtered XML, diagnostics, and child sitemap routes to enqueue.
	 * @throws RenderException When the XML cannot be parsed.
	 */
	private function filter_xml( Route $route, string $xml, array $planned_paths ): array {
		$warnings     = array();
		$child_routes = array();
		$filter       = new XmlRouteFilter();
		if ( null !== $route->feed_alias ) {
			$feed = $filter->filter_feed( $xml, home_url( '/' ), $planned_paths );
			$xml  = $feed['xml'];
			if ( $feed['removed'] > 0 ) {
				$warnings[] = array(
					'code'  => 'unsupported_feed_entries_filtered',
					'route' => $route->path,
				);
			}
		}
		if ( str_contains( $route->url, 'wp-sitemap.xml' ) ) {
			$child_routes = $this->discover_sitemap_children( $xml );
		}
		if ( preg_match( XmlRouteFilter::POST_SITEMAP_PATTERN, $route->url ) ) {
			$sitemap = $filter->filter_sitemap( $xml, home_url( '/' ), $planned_paths );
			$xml     = $sitemap['xml'];
			if ( $sitemap['removed'] > 0 ) {
				$warnings[] = array(
					'code'  => 'unsupported_sitemap_urls_filtered',
					'route' => $route->path,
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
	 * @return list<Route> Child sitemap routes.
	 * @throws RenderException When the sitemap index cannot be parsed.
	 */
	private function discover_sitemap_children( string &$xml ): array {
		$index = ( new XmlRouteFilter() )->filter_sitemap_index( $xml );
		$xml   = $index['xml'];

		if ( empty( $index['urls'] ) ) {
			return array();
		}

		return array_map(
			static fn( array $planned ): Route => new Route( url: $planned['url'], path: $planned['path'] ),
			( new RoutePlanner() )->plan( home_url( '/' ), $index['urls'] )
		);
	}
}
