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
	 * Unsupported public route prefixes, cached for this service instance.
	 *
	 * @var array<string, string>|null
	 */
	private ?array $unsupported_route_prefixes = null;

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
			throw new RenderException( 'The build output path must be a new writable directory.', 14 );
		}
		// Exclusive directory creation prevents concurrent builds from sharing one output tree.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Atomic creation of a private build directory prevents concurrent output collisions.
		if ( ! mkdir( $output_dir, 0755 ) ) {
			throw new RenderException( 'The build output path must be a new writable directory.', 14 );
		}

		try {
			$renderer      = Renderer::get_instance();
			$request_url   = $renderer->get_request_url( $request_url );
			$assets        = array();
			$route_queue   = $this->discover_routes();
			$route_queue[] = array(
				'url'          => home_url( '/staticberg-static-export-404-' . wp_generate_uuid4() . '/' ),
				'path'         => '404.html',
				'expected_404' => true,
			);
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
					$document = $documents[ $route['url'] ] ?? $renderer->render_document( $route['url'], $request_url, ! empty( $route['expected_404'] ) );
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
					$planned_paths = array_merge( array_column( $route_queue, 'path' ), array_column( $routes, 'path' ) );
					foreach ( $this->get_unsupported_link_warnings( $html, $route['path'], $planned_paths ) as $link_warning ) {
						$warnings[] = $link_warning;
					}
					if ( preg_match( '/(?:\?|&|&amp;)query-[^=&#\s]+-page=/i', $html ) ) {
						$warnings[] = array(
							'code'  => 'unsupported_independent_pagination',
							'route' => $route['path'],
						);
					}
					if ( preg_match( '/class=["\'][^"\']*post-page-numbers/i', $html ) ) {
						$warnings[] = array(
							'code'  => 'unsupported_multipage_content',
							'route' => $route['path'],
						);
					}
					foreach ( AssetCollector::get_instance()->collect( $html, home_url( '/' ), $output_dir, $request_url, $route['url'], $destination_url ) as $asset ) {
						$assets[] = $asset;
					}
					$html = UrlRewriter::get_instance()->rewrite_html( $html, home_url( '/' ), $destination_url, $route['url'], $feed_aliases );
				} else {
					if ( isset( $route['feed_alias'] ) && str_contains( $document['content_type'], 'xml' ) ) {
						$planned_paths = array_merge( array_column( $route_queue, 'path' ), array_column( $routes, 'path' ) );
						$feed          = ( new FeedDocumentProcessor() )->process( $html, home_url( '/' ), $planned_paths );
						$html          = $feed['xml'];
						if ( $feed['removed'] > 0 ) {
							$warnings[] = array(
								'code'  => 'unsupported_feed_entries_filtered',
								'route' => $route['path'],
							);
						}
					}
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
					if ( str_contains( $document['content_type'], 'xml' ) && preg_match( '#/wp-sitemap-posts-(?:post|page)-[0-9]+\.xml$#', $route['url'] ) ) {
						$planned_paths = array_merge( array_column( $route_queue, 'path' ), array_column( $routes, 'path' ) );
						$sitemap       = ( new SitemapDocumentProcessor() )->process( $html, home_url( '/' ), $planned_paths );
						$html          = $sitemap['xml'];
						if ( $sitemap['removed'] > 0 ) {
							$warnings[] = array(
								'code'  => 'unsupported_sitemap_urls_filtered',
								'route' => $route['path'],
							);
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
				unset( $route['expected_404'] );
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
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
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
		$path            = trailingslashit( untrailingslashit( $archive_url ) . '/' . $pagination_base . '/' . $page );

		return $path;
	}

	/**
	 * Reports links to explicitly unsupported WordPress endpoints without following them.
	 *
	 * @param string   $html Rendered route HTML.
	 * @param string   $route Static output path containing the link.
	 * @param string[] $planned_paths Static paths included in the current route plan.
	 * @return list<array{code: string, route: string}> Unsupported-link diagnostics.
	 */
	private function get_unsupported_link_warnings( string &$html, string $route, array $planned_paths ): array {
		$previous = libxml_use_internal_errors( true );
		$document = new \DOMDocument( '1.0', 'UTF-8' );
		$loaded   = $document->loadHTML( $html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $loaded ) {
			return array();
		}

		$site_host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		$warnings  = array();
		$modified  = false;
		$xpath     = new \DOMXPath( $document );
		foreach ( $xpath->query( '//*[@href or @action]' ) as $element ) {
			$attribute  = $element->hasAttribute( 'href' ) ? 'href' : 'action';
			$href       = $element->getAttribute( $attribute );
			$lookup_url = str_starts_with( $href, '?' ) ? home_url( '/' . $href ) : $href;
			$url        = UrlParser::parse( $lookup_url );
			if ( false === $url || 0 !== strcasecmp( $site_host, (string) ( $url['host'] ?? $site_host ) ) ) {
				continue;
			}

			$code           = $this->get_unsupported_path_link_code( $url['path'] ?? '' );
			$linked_post_id = url_to_postid( $lookup_url );
			if ( $linked_post_id > 0 ) {
				$linked_post = get_post( $linked_post_id );
				if ( $linked_post instanceof \WP_Post ) {
					$linked_url = get_permalink( $linked_post );
					try {
						$linked_route = ( new RoutePlanner() )->plan( home_url( '/' ), array( $linked_url ) )[0] ?? null;
					} catch ( RenderException $exception ) {
						$linked_route = null;
					}
					if ( null === $linked_route || ! in_array( $linked_route['path'], $planned_paths, true ) ) {
						// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement exposes the native camelCase tagName property.
						if ( 'href' === $attribute && in_array( strtolower( $element->tagName ), array( 'a', 'link' ), true ) ) {
							$element->removeAttribute( 'href' );
							$modified = true;
						}
						$code = 'unexported_internal_route_link';
					}
				}
			}
			if ( isset( $url['query'] ) ) {
				$query = array();
				parse_str( $url['query'], $query );
				if ( isset( $query['s'] ) ) {
					$code = 'unsupported_search_link';
				} elseif ( isset( $query['preview'] ) || isset( $query['preview_id'] ) ) {
					$code = 'unsupported_preview_link';
				} elseif ( isset( $query['author'] ) ) {
					$code = 'unsupported_author_archive_link';
				} elseif ( isset( $query['m'] ) || isset( $query['year'] ) ) {
					$code = 'unsupported_date_archive_link';
				} else {
					$route_query = $query;
					unset( $route_query['paged'] );
					$supported_feed = array( 'feed' ) === array_keys( $route_query )
						&& in_array( (string) $route_query['feed'], array( '', 'rss2', 'rss', 'rdf', 'atom' ), true );
					if ( ! empty( $route_query ) && ! $supported_feed && null === ( new QueryRouteMapper() )->map( $route_query ) ) {
						$code = 'unsupported_internal_route_link';
					}
				}
			}
			// Search forms encode the term in an input field rather than the action URL.
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement exposes the native camelCase tagName property.
			if ( 'form' === strtolower( $element->tagName ) && $xpath->query( './/input[@name="s"]', $element )->length > 0 ) {
				$code = 'unsupported_search_link';
			}
			if ( '' !== $code && ! in_array(
				array(
					'code'  => $code,
					'route' => $route,
				),
				$warnings,
				true
			) ) {
				$warnings[] = array(
					'code'  => $code,
					'route' => $route,
				);
			}
		}

		if ( $modified ) {
			$html = (string) $document->saveHTML();
		}
		return $warnings;
	}

	/**
	 * Identifies public WordPress route types intentionally excluded from static output.
	 *
	 * @param string $path Local URL path.
	 * @return string Diagnostic code, or an empty string for supported/unknown paths.
	 */
	private function get_unsupported_path_link_code( string $path ): string {
		$site_path = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		$path      = trim( rawurldecode( $path ), '/' );
		if ( '' !== $site_path && ( $path === $site_path || str_starts_with( $path, $site_path . '/' ) ) ) {
			$path = ltrim( substr( $path, strlen( $site_path ) ), '/' );
		}

		global $wp_rewrite;
		$author_base = is_object( $wp_rewrite )
			? trim( rtrim( $wp_rewrite->front ?? '', '/' ) . '/' . $wp_rewrite->author_base, '/' )
			: 'author';
		if ( 'wp-json' === $path || str_starts_with( $path, 'wp-json/' ) ) {
			return 'unsupported_rest_link';
		}
		if ( 'wp-admin' === $path || str_starts_with( $path, 'wp-admin/' ) ) {
			return 'unsupported_admin_link';
		}
		if ( '' !== $author_base && ( $path === $author_base || str_starts_with( $path, $author_base . '/' ) ) ) {
			return 'unsupported_author_archive_link';
		}
		if ( preg_match( '#(?:^|/)\d{4}/(?:0[1-9]|1[0-2])(?:/(?:0[1-9]|[12]\d|3[01]))?/?$#', $path ) ) {
			return 'unsupported_date_archive_link';
		}

		foreach ( $this->get_unsupported_route_prefixes() as $base => $code ) {
			if ( $path === $base || str_starts_with( $path, $base . '/' ) ) {
				return $code;
			}
		}

		return '';
	}

	/**
	 * Builds a public rewrite base, including the permalink front when configured.
	 *
	 * @param array<string, mixed> $rewrite Rewrite configuration.
	 * @return string Relative rewrite base.
	 */
	private function get_rewrite_base( array $rewrite ): string {
		global $wp_rewrite;
		$front = ! empty( $rewrite['with_front'] ) && is_object( $wp_rewrite ) ? $wp_rewrite->front : '';
		return trim( rtrim( $front, '/' ) . '/' . trim( $rewrite['slug'], '/' ), '/' );
	}

	/**
	 * Caches unsupported public route prefixes so HTML scanning does not query registries per link.
	 *
	 * @return array<string, string> Prefix-to-diagnostic-code map.
	 */
	private function get_unsupported_route_prefixes(): array {
		if ( null !== $this->unsupported_route_prefixes ) {
			return $this->unsupported_route_prefixes;
		}

		$prefixes = array();
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
			if ( in_array( $taxonomy->name, array( 'category', 'post_tag' ), true ) || ! is_array( $taxonomy->rewrite ) || empty( $taxonomy->rewrite['slug'] ) ) {
				continue;
			}
			$prefixes[ $this->get_rewrite_base( $taxonomy->rewrite ) ] = 'unsupported_taxonomy_archive_link';
		}
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $post_type ) {
			if ( in_array( $post_type->name, array( 'post', 'page', 'attachment' ), true ) || ! is_array( $post_type->rewrite ) || empty( $post_type->rewrite['slug'] ) ) {
				continue;
			}
			$prefixes[ $this->get_rewrite_base( $post_type->rewrite ) ] = 'unsupported_post_type_link';
		}

		$this->unsupported_route_prefixes = $prefixes;
		return $prefixes;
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
