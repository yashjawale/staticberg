<?php
/**
 * Coordinates a multi-page static build independently of its caller.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Traits\Singleton;

/**
 * Renders published pages and posts, copies required local assets, and writes static output.
 */
final class BuildService {
	use Singleton;

	/** Number of published objects fetched per route-discovery query. */
	private const ROUTE_BATCH_SIZE = 100;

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
		if ( is_dir( $output_dir ) || file_exists( $output_dir ) || ! wp_mkdir_p( $output_dir ) ) {
			throw new RenderException( 'The build output path must be a new writable directory.', 14 );
		}

		try {
			$renderer      = Renderer::get_instance();
			$request_url   = $renderer->get_request_url( $request_url );
			$assets        = array();
			$route_queue   = $this->discover_routes();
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
					if ( '2' !== $exception->get_error_code() ) {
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
					$document = $documents[ $route['url'] ] ?? $renderer->render_document( $route['url'], $request_url );
				} catch ( RenderException $exception ) {
					if ( ! empty( $route['optional'] ) && '2' === $exception->get_error_code() ) {
						$warnings[] = array(
							'code'  => 'optional_route_not_found',
							'route' => $route['path'],
						);
						continue;
					}
					throw $exception;
				}
				$html = $document['body'];
				if ( str_contains( $document['content_type'], 'html' ) ) {
					foreach ( AssetCollector::get_instance()->collect( $html, home_url( '/' ), $output_dir, $request_url, $route['url'], $destination_url ) as $asset ) {
						$assets[] = $asset;
					}
					$html = UrlRewriter::get_instance()->rewrite_html( $html, home_url( '/' ), $destination_url, $route['url'], $feed_aliases );
				} else {
					if ( isset( $route['feed_alias'] ) ) {
						foreach ( AssetCollector::get_instance()->collect_xml( $html, home_url( '/' ), $output_dir, $request_url, $route['url'], $destination_url ) as $asset ) {
							$assets[] = $asset;
						}
					}
					if ( str_contains( $document['content_type'], 'xml' ) && str_contains( $route['url'], 'wp-sitemap.xml' ) ) {
						// Sitemap indexes discover child routes at render time; enqueue them for the same build pass.
						foreach ( $this->discover_sitemap_children( $html ) as $child_route ) {
							$route_queue[] = $child_route;
						}
					}
					$html = str_contains( $document['content_type'], 'xml' )
						? UrlRewriter::get_instance()->rewrite_xml( $html, home_url( '/' ), $destination_url, $route['url'], $feed_aliases )
						: UrlRewriter::get_instance()->rewrite_text( $html, home_url( '/' ), $destination_url );
				}
				$target = trailingslashit( $output_dir ) . $route['path'];
				if ( ! wp_mkdir_p( dirname( $target ) ) ) {
					throw new RenderException( 'A route output directory could not be created.', 15 );
				}
				// Build output is a private local staging tree; WP_Filesystem would require interactive credentials.
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write to the private build staging directory without interactive WP_Filesystem credentials.
				if ( false === file_put_contents( $target, $html, LOCK_EX ) ) {
					throw new RenderException( 'A rendered route could not be written to static output.', 15 );
				}
				if ( isset( $route['feed_alias'] ) ) {
					// Some static hosts serve directory indexes as HTML; the explicit XML alias preserves the feed content type.
					$alias = trailingslashit( $output_dir ) . $route['feed_alias'];
					// Build output is a private local staging tree; WP_Filesystem would require interactive credentials.
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write the feed alias to the private build output directory.
					if ( false === file_put_contents( $alias, $html, LOCK_EX ) ) {
						throw new RenderException( 'A feed XML alias could not be written to static output.', 30 );
					}
					$routes[] = array(
						'url'  => $route['url'],
						'path' => $route['feed_alias'],
					);
				}
				unset( $route['optional'] );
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
				throw new RenderException( 'The route manifest could not be written to static output.', 27 );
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
			throw new RenderException( 'The static site build failed.', 16, $exception );
		}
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
		}
		if ( function_exists( 'wp_sitemaps_get_server' ) && 1 === (int) get_option( 'blog_public' ) ) {
			$sitemap_server = wp_sitemaps_get_server();
			if ( is_object( $sitemap_server ) && method_exists( $sitemap_server, 'sitemaps_enabled' ) && $sitemap_server->sitemaps_enabled() ) {
				$urls[] = home_url( '/wp-sitemap.xml' );
			}
		}
		$urls[] = home_url( '/robots.txt' );

		$routes      = ( new RoutePlanner() )->plan( $site_url, $urls );
		$sitemap_url = home_url( '/wp-sitemap.xml' );
		foreach ( $routes as &$route ) {
			if ( $route['url'] === $sitemap_url ) {
				$route['optional'] = true;
			}
		}
		unset( $route );
		$routes = array_merge( $routes, $this->get_feed_routes() );
		$paths  = array();
		foreach ( $routes as $route ) {
			if ( isset( $paths[ $route['path'] ] ) ) {
				throw new RenderException( 'A feed route collides with another static output path.', 31 );
			}
			$paths[ $route['path'] ] = true;
			if ( isset( $route['feed_alias'] ) ) {
				if ( isset( $paths[ $route['feed_alias'] ] ) ) {
					throw new RenderException( 'A feed XML alias collides with another static output path.', 31 );
				}
				$paths[ $route['feed_alias'] ] = true;
			}
		}

		return $routes;
	}

	/**
	 * Creates routes for WordPress's public post feed formats.
	 *
	 * @return list<array{url: string, path: string, feed_alias: string}> WordPress feed routes and static XML aliases.
	 */
	private function get_feed_routes(): array {
		$feeds  = array(
			''     => array( 'feed/index.html', 'feed.xml' ),
			'rss2' => array( 'feed/rss2/index.html', 'feed-rss2.xml' ),
			'rss'  => array( 'feed/rss/index.html', 'feed-rss.xml' ),
			'rdf'  => array( 'feed/rdf/index.html', 'feed-rdf.xml' ),
			'atom' => array( 'feed/atom/index.html', 'feed-atom.xml' ),
		);
		$routes = array();
		$seen   = array();
		foreach ( $feeds as $format => $output ) {
			$url = '' === $format ? get_feed_link() : get_feed_link( $format );
			if ( isset( $seen[ $url ] ) ) {
				continue;
			}
			$seen[ $url ] = true;
			$routes[]     = array(
				'url'        => $url,
				'path'       => $output[0],
				'feed_alias' => $output[1],
				'optional'   => true,
			);
		}

		return $routes;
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
