<?php
/**
 * Identifies unsupported and unexported internal links in rendered pages.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Reports unsupported route types and removes links to routes omitted from a build.
 */
final class RouteLinkDiagnostics {
	/**
	 * Warning codes of links that are replaced by their text, and the code reported after replacing.
	 */
	private const REMOVED_LINKS = array(
		'unsupported_author_archive_link' => 'author_archive_link_removed',
		'unsupported_admin_link'          => 'admin_link_removed',
		'unsupported_date_archive_link'   => 'date_archive_link_removed',
	);

	/**
	 * Unsupported public route prefixes, cached for this build service instance.
	 *
	 * @var array<string, string>|null
	 */
	private ?array $unsupported_route_prefixes = null;

	/**
	 * Scans rendered HTML and returns diagnostics for unsupported internal links.
	 *
	 * Links that can never work without WordPress (author and date archives, and the admin) are replaced by
	 * their text, links to content that is not exported lose their address, and the page numbers of a post
	 * split by Page Breaks are removed.
	 *
	 * @param string                                                                $html Rendered route HTML, updated when links are removed.
	 * @param string                                                                $route Static output path containing the link.
	 * @param string[]                                                              $planned_paths Static paths included in the current route plan.
	 * @param list<array{code: string, route: string, target: string, tag: string}> $details Gets the address and element of each reported link added to it.
	 * @param string                                                                $search_url Address of the static results page, when the site has one; links to it work.
	 * @return list<array{code: string, route: string, target?: string}> Unsupported-link diagnostics, one per address for links that will not work.
	 */
	public function inspect( string &$html, string $route, array $planned_paths, array &$details = array(), string $search_url = '' ): array {
		$document = Markup::load_html( $html );
		if ( null === $document ) {
			return array();
		}

		$site_host = strtolower( (string) UrlParser::parse( home_url( '/' ), PHP_URL_HOST ) );
		$warnings  = array();
		$modified  = false;
		$xpath     = new \DOMXPath( $document );
		if ( $this->remove_page_numbers( $xpath ) ) {
			$warnings[] = array(
				'code'  => 'unsupported_multipage_content',
				'route' => $route,
			);
			$modified   = true;
		}
		foreach ( $xpath->query( '//*[@href or @action]' ) as $element ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement exposes the native camelCase tagName property.
			$tag       = strtolower( $element->tagName );
			$attribute = $element->hasAttribute( 'href' ) ? 'href' : 'action';
			$href      = $element->getAttribute( $attribute );
			if ( '' !== $search_url && strtok( $href, '?#' ) === $search_url ) {
				continue;
			}
			// The URL rewriter points a feed declaration at a static feed or removes it, so it is never left broken.
			if ( 'link' === $tag && preg_match( '#(?:rss|atom|rdf)\+xml#i', $element->getAttribute( 'type' ) ) ) {
				continue;
			}
			$lookup_url = str_starts_with( $href, '?' ) ? home_url( '/' . $href ) : $href;
			$url        = UrlParser::parse( $lookup_url );
			if ( false === $url || 0 !== strcasecmp( $site_host, (string) ( $url['host'] ?? $site_host ) ) ) {
				continue;
			}

			// Resolve pretty and query-style links through WordPress so private or omitted posts can be distinguished from unknown URLs.
			$code = $this->get_unsupported_path_link_code( $url['path'] ?? '' );
			// An address the build exports works, even when it looks like an unsupported one (a page named `author`, say).
			if ( '' !== $code ) {
				$own_route = ( new RoutePlanner() )->plan_one( home_url( '/' ), $lookup_url );
				if ( null !== $own_route && in_array( $own_route['path'], $planned_paths, true ) ) {
					$code = '';
				}
			}
			$linked_post_id = url_to_postid( $lookup_url );
			if ( $linked_post_id > 0 ) {
				$linked_post = get_post( $linked_post_id );
				if ( $linked_post instanceof \WP_Post ) {
					$linked_url   = get_permalink( $linked_post );
					$linked_route = ( new RoutePlanner() )->plan_one( home_url( '/' ), $linked_url );
					if ( null === $linked_route || ! in_array( $linked_route['path'], $planned_paths, true ) ) {
						if ( 'href' === $attribute && in_array( $tag, array( 'a', 'link' ), true ) ) {
							$element->removeAttribute( 'href' );
							$modified = true;
						}
						$code = 'unexported_internal_route_link';
					}
				}
			}
			// A query on a file, such as a stylesheet's `?ver=`, names no route: the file is copied and served as it is.
			if ( isset( $url['query'] ) && ! UrlParser::is_file_path( $url['path'] ?? '' ) ) {
				$query = array();
				parse_str( $url['query'], $query );
				if ( isset( $query['s'] ) ) {
					$code = 'unsupported_search_link';
				} elseif ( isset( $query['preview'] ) || isset( $query['preview_id'] ) ) {
					$code = 'unsupported_preview_link';
				} elseif ( isset( $query['author'] ) || isset( $query['author_name'] ) ) {
					$code = 'unsupported_author_archive_link';
				} elseif ( isset( $query['m'] ) || isset( $query['year'] ) ) {
					$code = 'unsupported_date_archive_link';
				} elseif ( '' === $code ) {
					// A code the path already gave is more specific, as for `wp-login.php?redirect_to=…`, so it stays.
					// Feed endpoints are exported separately; their query-style URLs are valid even though they are not content routes.
					$resolved       = ( new QueryRouteMapper() )->resolve( $query );
					$route_query    = $resolved['remaining'];
					$supported_feed = array( 'feed' ) === array_keys( $route_query )
						&& isset( RoutePlanner::FEED_ALIASES[ (string) $route_query['feed'] ] );
					// A Query Loop's page numbers are reported once for the page, as independent pagination.
					$loop_pages = array() === preg_grep( '/^query-.+-page$/', array_keys( $route_query ), PREG_GREP_INVERT );
					if ( ! empty( $route_query ) && ! $supported_feed && ! $loop_pages && null === $resolved['path'] ) {
						$code = 'unsupported_internal_route_link';
					}
				}
			}
			// Search forms encode the term in an input field rather than the action URL.
			if ( 'form' === $tag && $xpath->query( './/input[@name="s"]', $element )->length > 0 ) {
				$code = 'unsupported_search_link';
			}
			// A link a visitor can click but that can never work keeps its text and loses the link.
			if ( isset( self::REMOVED_LINKS[ $code ] ) && 'a' === $tag ) {
				$this->unwrap( $element );
				$code     = self::REMOVED_LINKS[ $code ];
				$modified = true;
			}
			if ( '' !== $code ) {
				$target    = $this->reported_target( $href, $url );
				$details[] = array(
					'code'   => $code,
					'route'  => $route,
					'target' => $target,
					'tag'    => $tag,
				);
				$warning   = array(
					'code'  => $code,
					'route' => $route,
				);
				// Search is one feature however it is linked, and the rest report one change made to every such link.
				if ( 'unsupported_search_link' !== $code && 'unexported_internal_route_link' !== $code && ! in_array( $code, self::REMOVED_LINKS, true ) ) {
					$warning['target'] = $target;
				}
				if ( ! in_array( $warning, $warnings, true ) ) {
					$warnings[] = $warning;
				}
			}
		}

		if ( $modified ) {
			$html = (string) $document->saveHTML();
		}
		return $warnings;
	}

	/**
	 * Writes a link's address for a report, giving an address on the site as its path below the site.
	 *
	 * The manifest is published with the site, so what it names must not carry the authoring site's address.
	 *
	 * @param string               $href Address as written in the page.
	 * @param array<string, mixed> $url  Parsed form of the address.
	 * @return string Path, or the address as written when it was already relative.
	 */
	private function reported_target( string $href, array $url ): string {
		$home   = (array) UrlParser::parse( home_url( '/' ) );
		$target = (string) strtok( $href, '#' );
		if ( isset( UrlParser::parse( $href )['host'] ) ) {
			$path   = UrlParser::strip_base_path( $url['path'] ?? '/', $home['path'] ?? '' );
			$target = ( '' === $path ? '/' : $path ) . ( isset( $url['query'] ) ? '?' . $url['query'] : '' );
		}
		// A query can repeat the site's address, percent-encoded.
		if ( str_contains( strtolower( rawurldecode( $target ) ), strtolower( (string) ( $home['host'] ?? '' ) ) ) ) {
			$target = (string) strtok( $target, '?' );
		}

		return $target;
	}

	/**
	 * Removes the page numbers WordPress adds under a post split by Page Breaks.
	 *
	 * Only the first page is exported, so the numbers would lead nowhere. Core's surrounding paragraph goes
	 * with them; under a theme's own wrapper only the numbers do.
	 *
	 * @param \DOMXPath $xpath Query object of the page.
	 * @return bool Whether the page had any.
	 */
	private function remove_page_numbers( \DOMXPath $xpath ): bool {
		$has_class = static fn( string $name ): string => 'contains(concat(" ", normalize-space(@class), " "), " ' . $name . ' ")';
		$found     = false;
		foreach ( $xpath->query( '//*[' . $has_class( 'post-page-numbers' ) . ']' ) as $number ) {
			$found = true;
			$node  = $xpath->query( 'parent::*[' . $has_class( 'post-nav-links' ) . ']', $number )->item( 0 ) ?? $number;
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native camelCase parentNode property.
			$parent = $node->parentNode;
			// Null once an earlier number took the shared paragraph out.
			if ( null !== $parent ) {
				$parent->removeChild( $node );
			}
		}

		return $found;
	}

	/**
	 * Replaces an element with its contents.
	 *
	 * @param \DOMElement $element Element to remove.
	 */
	private function unwrap( \DOMElement $element ): void {
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native camelCase parentNode property.
		$parent = $element->parentNode;
		if ( null === $parent ) {
			return;
		}
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native camelCase firstChild property.
		while ( null !== $element->firstChild ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native camelCase firstChild property.
			$parent->insertBefore( $element->firstChild, $element );
		}
		$parent->removeChild( $element );
	}

	/**
	 * Identifies public WordPress route types intentionally excluded from static output.
	 *
	 * @param string $path Local URL path.
	 * @return string Diagnostic code, or an empty string for supported/unknown paths.
	 */
	private function get_unsupported_path_link_code( string $path ): string {
		$site_path = '/' . trim( (string) UrlParser::parse( home_url( '/' ), PHP_URL_PATH ), '/' );
		$path      = trim( UrlParser::strip_base_path( '/' . trim( rawurldecode( $path ), '/' ), $site_path ), '/' );

		global $wp_rewrite;
		$author_base = is_object( $wp_rewrite )
			? trim( rtrim( $wp_rewrite->front ?? '', '/' ) . '/' . $wp_rewrite->author_base, '/' )
			: 'author';
		// A site can move the REST API to another address.
		$rest_prefix = trim( rest_get_url_prefix(), '/' );
		if ( $path === $rest_prefix || str_starts_with( $path, $rest_prefix . '/' ) ) {
			return 'unsupported_rest_link';
		}
		if ( 'wp-admin' === $path || str_starts_with( $path, 'wp-admin/' ) || 'wp-login.php' === $path ) {
			return 'unsupported_admin_link';
		}
		if ( '' !== $author_base && ( $path === $author_base || str_starts_with( $path, $author_base . '/' ) ) ) {
			return 'unsupported_author_archive_link';
		}
		if ( $this->is_date_archive_path( $path ) ) {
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
	 * Tells whether a path is a year, month, or day archive under the configured permalinks.
	 *
	 * WordPress's own structures decide the order and any prefix, so `category/2026` is not taken for a year.
	 * Plain permalinks have none; their `?m=` and `?year=` links are recognized from the query.
	 *
	 * @param string $path Path below the site, without surrounding slashes.
	 * @return bool Whether it names a date archive.
	 */
	private function is_date_archive_path( string $path ): bool {
		global $wp_rewrite;
		if ( ! is_object( $wp_rewrite ) ) {
			return false;
		}
		foreach ( array( $wp_rewrite->get_year_permastruct(), $wp_rewrite->get_month_permastruct(), $wp_rewrite->get_day_permastruct() ) as $structure ) {
			if ( ! is_string( $structure ) || '' === $structure ) {
				continue;
			}
			$pattern = strtr(
				preg_quote( trim( $structure, '/' ), '#' ),
				array(
					'%year%'     => '\d{4}',
					'%monthnum%' => '(?:0[1-9]|1[0-2])',
					'%day%'      => '(?:0[1-9]|[12]\d|3[01])',
				)
			);
			if ( 1 === preg_match( '#^' . $pattern . '$#', $path ) ) {
				return true;
			}
		}

		return false;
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

		// Snapshot public route registrations once; this scan runs for every rendered HTML document.
		$prefixes = array();
		$exported = PublicPostTypes::taxonomies();
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
			if ( in_array( $taxonomy->name, $exported, true ) || ! is_array( $taxonomy->rewrite ) || empty( $taxonomy->rewrite['slug'] ) ) {
				continue;
			}
			$prefixes[ $this->get_rewrite_base( $taxonomy->rewrite ) ] = 'unsupported_taxonomy_archive_link';
		}
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $post_type ) {
			if ( 'attachment' === $post_type->name || in_array( $post_type->name, PublicPostTypes::all(), true ) || ! is_array( $post_type->rewrite ) || empty( $post_type->rewrite['slug'] ) ) {
				continue;
			}
			$prefixes[ $this->get_rewrite_base( $post_type->rewrite ) ] = 'unsupported_post_type_link';
		}

		$this->unsupported_route_prefixes = $prefixes;
		return $prefixes;
	}
}
