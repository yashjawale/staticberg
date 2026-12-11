<?php
/**
 * Finds the routes a static build renders.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Lists the homepage, published pages and posts, listing pages, term archives, sitemap, robots file, feeds, and 404 page without crawling the site.
 */
final class RouteDiscovery {
	/** Number of published objects fetched per route-discovery query. */
	private const ROUTE_BATCH_SIZE = 100;

	/**
	 * Discovers the homepage and published page/post routes without crawling the site.
	 *
	 * @return list<Route> Routes in render order.
	 * @throws RenderException When routes collide or cannot be mapped safely.
	 */
	public function discover(): array {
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

		$sitemap_url = home_url( '/wp-sitemap.xml' );
		$robots_url  = home_url( '/robots.txt' );
		$routes      = array();
		foreach ( ( new RoutePlanner() )->plan( $site_url, $urls ) as $planned ) {
			$routes[] = new Route(
				url: $planned['url'],
				path: $planned['path'],
				// Without rewrite rules WordPress treats /robots.txt as the front page and redirects it, so fetch the query form of the same document.
				fetch_url: $planned['url'] === $robots_url && '' === (string) get_option( 'permalink_structure' ) ? home_url( '/?robots=1' ) : null,
				optional: $planned['url'] === $sitemap_url
			);
		}

		$routes = array_merge( $routes, $this->get_feed_routes() );
		$paths  = array();
		foreach ( $routes as $route ) {
			if ( isset( $paths[ $route->path ] ) ) {
				throw new RenderException( 'route_collision', 'A feed route collides with another static output path.' );
			}
			$paths[ $route->path ] = true;
			if ( null !== $route->feed_alias ) {
				if ( isset( $paths[ $route->feed_alias ] ) ) {
					throw new RenderException( 'route_collision', 'A feed XML alias collides with another static output path.' );
				}
				$paths[ $route->feed_alias ] = true;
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
	 * @return list<Route> WordPress feed routes and static XML aliases.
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
			$routes[]     = new Route(
				url: $url,
				path: '' === $format ? 'feed/index.html' : 'feed/' . $format . '/index.html',
				feed_alias: $alias,
				optional: true
			);
		}

		return $routes;
	}

	/**
	 * Creates the route that renders WordPress's 404 template into `404.html`.
	 *
	 * @return Route Route for a URL that cannot exist.
	 */
	public function not_found(): Route {
		// Without rewrite rules any path renders the front page, so ask for a missing post by name to get WordPress's real 404.
		$missing_slug = 'staticberg-static-export-404-' . wp_generate_uuid4();

		return new Route(
			url: '' === (string) get_option( 'permalink_structure' ) ? home_url( '/?name=' . $missing_slug ) : home_url( '/' . $missing_slug . '/' ),
			path: '404.html',
			expected_404: true
		);
	}
}
