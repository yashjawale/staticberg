<?php
/**
 * Finds every page a static build renders.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Collects the site's public URLs in bounded steps, then plans them as the render queue.
 *
 * Progress lives in {@see BuildState}: `content`, `listings`, and one `terms:<taxonomy>` stage for each taxonomy
 * with archives add URLs, and the last stage turns them into routes.
 */
final class RouteDiscovery {
	/** Published objects or terms fetched per query. */
	private const BATCH_SIZE = 100;

	/** Prefix of a term stage, so that no taxonomy's name can be read as another stage. */
	private const TERM_STAGE = 'terms:';

	/**
	 * Runs the next part of route discovery: one batch of content or terms, or the final route plan.
	 *
	 * @param BuildState $state Build in the `discover` phase.
	 * @throws RenderException When routes collide or cannot be mapped safely.
	 */
	public function advance( BuildState $state ): void {
		if ( str_starts_with( $state->discovery_stage, self::TERM_STAGE ) ) {
			$this->add_term_archive_routes( $state, substr( $state->discovery_stage, strlen( self::TERM_STAGE ) ) );
			return;
		}
		match ( $state->discovery_stage ) {
			'content'  => $this->discover_content( $state ),
			'listings' => $this->discover_listings( $state ),
			default    => $this->plan_routes( $state ),
		};
	}

	/**
	 * Adds one batch of published page, post, and custom post type permalinks.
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
				'post_type'        => PublicPostTypes::all(),
				'post_status'      => 'publish',
				'posts_per_page'   => self::BATCH_SIZE,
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
		if ( count( $objects ) < self::BATCH_SIZE ) {
			$state->discovery_stage  = 'listings';
			$state->discovery_cursor = 0;
		}
	}

	/**
	 * Adds the posts page, the post type archives, and the pagination of each.
	 *
	 * @param BuildState $state Current build.
	 */
	private function discover_listings( BuildState $state ): void {
		$posts_page = (int) get_option( 'page_for_posts' );
		if ( $posts_page > 0 ) {
			$state->urls[] = get_permalink( $posts_page );
			$this->add_listing_routes( $state, get_permalink( $posts_page ) );
		} elseif ( 'posts' === get_option( 'show_on_front' ) ) {
			$this->add_listing_routes( $state, home_url( '/' ) );
		}
		foreach ( PublicPostTypes::custom() as $post_type ) {
			// False for a type registered without an archive.
			$archive_url = get_post_type_archive_link( $post_type );
			if ( false === $archive_url ) {
				continue;
			}
			$state->urls[]                  = $archive_url;
			$state->sources[ $archive_url ] = array(
				'type'      => 'archive',
				'id'        => 0,
				'post_type' => $post_type,
			);
			$this->add_pagination_routes( $state, $archive_url, $this->count_archive_pages( array( 'post_type' => $post_type ) ) );
		}
		$state->discovery_stage = self::TERM_STAGE . PublicPostTypes::taxonomies()[0];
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
	 * Adds valid pagination URLs for the posts listing.
	 *
	 * @param BuildState $state       Current build, whose URLs are added to.
	 * @param string     $archive_url Listing URL.
	 */
	private function add_listing_routes( BuildState $state, string $archive_url ): void {
		$per_page = (int) get_option( 'posts_per_page', 10 );
		if ( $per_page <= 0 ) {
			return;
		}
		$query = new \WP_Query(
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
		);
		$this->add_pagination_routes( $state, $archive_url, (int) $query->max_num_pages );
	}

	/**
	 * Adds the address of every page of a listing after the first.
	 *
	 * @param BuildState $state       Current build, whose URLs are added to.
	 * @param string     $archive_url Listing URL.
	 * @param int        $pages       Number of pages the listing has.
	 */
	private function add_pagination_routes( BuildState $state, string $archive_url, int $pages ): void {
		for ( $page = 2; $page <= $pages; ++$page ) {
			$state->urls[] = $this->get_pagination_url( $archive_url, $page );
		}
	}

	/**
	 * Counts a post type or term archive's pages the way WordPress does when it serves the archive.
	 *
	 * Plugins often set what and how much their archive shows in `pre_get_posts`, for the main query of that
	 * archive only, so the count runs as that query. A wrong count asks for a page that does not exist, or misses one.
	 *
	 * @param array<string, string> $query_vars Query variables of the archive's address.
	 * @return int Number of pages.
	 */
	private function count_archive_pages( array $query_vars ): int {
		// Both globals: `$query->is_main_query()` reads one, and `is_post_type_archive()` the other.
		global $wp_query, $wp_the_query;
		$previous = array( $wp_query, $wp_the_query );
		$query    = new \WP_Query();
		try {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below; hooks must see this as the main query.
			$wp_query = $query;
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below; hooks must see this as the main query.
			$wp_the_query = $query;
			// No page size: the site's setting applies unless a plugin changes it.
			$query->query(
				$query_vars + array(
					'post_status'  => 'publish',
					'fields'       => 'ids',
					'has_password' => false,
				)
			);
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Puts the globals back.
			list( $wp_query, $wp_the_query ) = $previous;
		}

		return (int) $query->max_num_pages;
	}

	/**
	 * Discovers one batch of a taxonomy's term archives and their in-range pagination.
	 *
	 * @param BuildState $state    Current build.
	 * @param string     $taxonomy Taxonomy with archives.
	 */
	private function add_term_archive_routes( BuildState $state, string $taxonomy ): void {
		$terms     = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'number'     => self::BATCH_SIZE,
				'offset'     => $state->discovery_cursor,
				'orderby'    => 'term_id',
				'order'      => 'ASC',
			)
		);
		$terms     = is_wp_error( $terms ) ? array() : $terms;
		$query_var = (string) get_taxonomy( $taxonomy )?->query_var;

		foreach ( $terms as $term ) {
			$archive_url = get_term_link( $term );
			if ( is_wp_error( $archive_url ) ) {
				continue;
			}
			// A taxonomy registered without a query variable of its own is asked for by name.
			$query_vars = '' === $query_var ? array(
				'taxonomy' => $taxonomy,
				'term'     => $term->slug,
			) : array( $query_var => $term->slug );
			$this->add_pagination_routes( $state, $archive_url, $this->count_archive_pages( $query_vars ) );
			$state->urls[] = $archive_url;
			$this->remember_source( $state, $archive_url, 'term', (int) $term->term_id, $taxonomy );
		}

		// Keep memory bounded while still discovering empty terms and every later batch.
		$state->discovery_cursor += count( $terms );
		if ( count( $terms ) < self::BATCH_SIZE ) {
			$taxonomies              = PublicPostTypes::taxonomies();
			$position                = array_search( $taxonomy, $taxonomies, true );
			$next                    = false === $position ? null : ( $taxonomies[ $position + 1 ] ?? null );
			$state->discovery_stage  = null === $next ? 'plan' : self::TERM_STAGE . $next;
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
}
