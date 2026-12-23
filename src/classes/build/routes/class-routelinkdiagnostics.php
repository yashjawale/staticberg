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
	 * Links that can never work without WordPress (author archives and the admin) are replaced by their
	 * text, and links to content that is not exported lose their address.
	 *
	 * @param string                                                                $html Rendered route HTML, updated when links are removed.
	 * @param string                                                                $route Static output path containing the link.
	 * @param string[]                                                              $planned_paths Static paths included in the current route plan.
	 * @param list<array{code: string, route: string, target: string, tag: string}> $details Gets the address and element of each reported link added to it.
	 * @return list<array{code: string, route: string}> Unsupported-link diagnostics.
	 */
	public function inspect( string &$html, string $route, array $planned_paths, array &$details = array() ): array {
		$document = Markup::load_html( $html );
		if ( null === $document ) {
			return array();
		}

		$site_host = strtolower( (string) UrlParser::parse( home_url( '/' ), PHP_URL_HOST ) );
		$warnings  = array();
		$modified  = false;
		$xpath     = new \DOMXPath( $document );
		foreach ( $xpath->query( '//*[@href or @action]' ) as $element ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement exposes the native camelCase tagName property.
			$tag        = strtolower( $element->tagName );
			$attribute  = $element->hasAttribute( 'href' ) ? 'href' : 'action';
			$href       = $element->getAttribute( $attribute );
			$lookup_url = str_starts_with( $href, '?' ) ? home_url( '/' . $href ) : $href;
			$url        = UrlParser::parse( $lookup_url );
			if ( false === $url || 0 !== strcasecmp( $site_host, (string) ( $url['host'] ?? $site_host ) ) ) {
				continue;
			}

			// Resolve pretty and query-style links through WordPress so private or omitted posts can be distinguished from unknown URLs.
			$code           = $this->get_unsupported_path_link_code( $url['path'] ?? '' );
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
			if ( isset( $url['query'] ) ) {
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
				} else {
					// Feed endpoints are exported separately; their query-style URLs are valid even though they are not content routes.
					$resolved       = ( new QueryRouteMapper() )->resolve( $query );
					$route_query    = $resolved['remaining'];
					$supported_feed = array( 'feed' ) === array_keys( $route_query )
						&& isset( RoutePlanner::FEED_ALIASES[ (string) $route_query['feed'] ] );
					if ( ! empty( $route_query ) && ! $supported_feed && null === $resolved['path'] ) {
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
				$details[] = array(
					'code'   => $code,
					'route'  => $route,
					'target' => $href,
					'tag'    => $tag,
				);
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
		$site_path = trim( (string) UrlParser::parse( home_url( '/' ), PHP_URL_PATH ), '/' );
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
		if ( 'wp-admin' === $path || str_starts_with( $path, 'wp-admin/' ) || 'wp-login.php' === $path ) {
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

		// Snapshot public route registrations once; this scan runs for every rendered HTML document.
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
}
