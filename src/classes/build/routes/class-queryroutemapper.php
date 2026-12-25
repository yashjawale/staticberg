<?php
/**
 * Maps WordPress query-style public routes to stable static paths.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Source\DocsPostType;

/**
 * Resolves query-string routes that cannot be represented by a static host.
 */
final class QueryRouteMapper {
	/**
	 * Splits a route query into its page number and the static path of what is left.
	 *
	 * Callers use this instead of pairing `paged` handling with `map()` themselves, so every route
	 * reader agrees on which page number is valid.
	 *
	 * @param array<string, mixed> $query Parsed query arguments.
	 * @return array{path: string|null, paged: int, remaining: array<string, mixed>} Static path (null when unmapped), page number (0 unless greater than 1), and the query arguments without `paged`.
	 */
	public function resolve( array $query ): array {
		// A `paged[]=2` array value would raise an array-to-string warning, so only strings are considered.
		$paged = isset( $query['paged'] ) && is_string( $query['paged'] ) && ctype_digit( $query['paged'] ) && (int) $query['paged'] > 1
			? (int) $query['paged']
			: 0;
		unset( $query['paged'] );

		return array(
			'path'      => $this->map( $query ),
			'paged'     => $paged,
			'remaining' => $query,
		);
	}

	/**
	 * Converts a supported WordPress route query into a path without leading or trailing slashes.
	 *
	 * @param array<string, mixed> $query Route query arguments without pagination.
	 * @return string|null Static route path, or null when the query is unsupported.
	 */
	public function map( array $query ): ?string {
		if ( 1 !== count( $query ) || ! function_exists( 'get_option' ) ) {
			return null;
		}

		if ( isset( $query['page_id'] ) ) {
			$page_id = absint( $query['page_id'] );
			$page    = get_post( $page_id );
			if ( ! $page instanceof \WP_Post || 'page' !== $page->post_type || 'publish' !== $page->post_status || '' !== $page->post_password ) {
				return null;
			}
			if ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $page_id ) {
				return '';
			}
			return $this->get_pretty_permalink_path( get_permalink( $page ) ) ?? $this->decode_slug_path( (string) get_page_uri( $page ) );
		}

		if ( isset( $query['p'] ) ) {
			$post = get_post( absint( $query['p'] ) );
			if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, array( 'post', 'page', DocsPostType::NAME ), true ) || 'publish' !== $post->post_status || '' !== $post->post_password ) {
				return null;
			}
			if ( 'page' === $post->post_type && 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === (int) $post->ID ) {
				return '';
			}
			return $this->get_pretty_permalink_path( get_permalink( $post ) ) ?? $this->decode_slug_path( 'post' === $post->post_type ? $post->post_name : (string) get_page_uri( $post ) );
		}

		// The form of a documentation page's address without pretty permalinks.
		if ( isset( $query[ DocsPostType::NAME ] ) && is_string( $query[ DocsPostType::NAME ] ) ) {
			$doc = get_page_by_path( $query[ DocsPostType::NAME ], OBJECT, DocsPostType::NAME );
			return $doc instanceof \WP_Post && 'publish' === $doc->post_status && '' === $doc->post_password ? $this->decode_slug_path( (string) get_page_uri( $doc ) ) : null;
		}

		if ( isset( $query['cat'] ) ) {
			return $this->get_term_archive_path( get_term( absint( $query['cat'] ), 'category' ) );
		}

		if ( isset( $query['tag_id'] ) ) {
			return $this->get_term_archive_path( get_term( absint( $query['tag_id'] ), 'post_tag' ) );
		}

		if ( isset( $query['tag'] ) && is_string( $query['tag'] ) ) {
			return $this->get_term_archive_path( get_term_by( 'slug', sanitize_title( $query['tag'] ), 'post_tag' ) );
		}

		return null;
	}

	/**
	 * Maps a category or tag lookup result to its archive path.
	 *
	 * @param mixed $term Result of a term lookup, which is not a term when nothing was found.
	 * @return string|null Relative static route path, or null when there is no such archive.
	 */
	private function get_term_archive_path( mixed $term ): ?string {
		if ( ! $term instanceof \WP_Term ) {
			return null;
		}
		$term_url = get_term_link( $term );
		if ( is_wp_error( $term_url ) ) {
			return null;
		}

		return $this->get_pretty_permalink_path( $term_url )
			?? $this->decode_slug_path( 'category' === $term->taxonomy ? $this->get_category_path( $term ) : $this->get_term_base_path( 'tag_base', 'tag', $term->slug ) );
	}

	/**
	 * Turns a path of stored slugs into the path a browser's request for it decodes to.
	 *
	 * WordPress stores a non-Latin slug percent-encoded, and a folder of that literal name is never requested.
	 *
	 * @param string $path Slugs joined by slashes.
	 * @return string Decoded path without leading or trailing slashes.
	 */
	public function decode_slug_path( string $path ): string {
		return trim( rawurldecode( $path ), '/' );
	}

	/**
	 * Maps a pretty permalink using WordPress's configured permalink builders.
	 *
	 * @param string $url WordPress-generated permalink.
	 * @return string|null Relative path, or null for query-style URLs.
	 */
	private function get_pretty_permalink_path( string $url ): ?string {
		$parts = UrlParser::parse( $url );
		$home  = UrlParser::parse( home_url( '/' ) );
		if ( ! is_array( $parts ) || isset( $parts['query'] ) || ! is_array( $home ) || strtolower( (string) ( $parts['host'] ?? '' ) ) !== strtolower( (string) ( $home['host'] ?? '' ) ) ) {
			return null;
		}

		$path      = rawurldecode( $parts['path'] ?? '/' );
		$home_path = rtrim( $home['path'] ?? '', '/' );
		if ( '' !== $home_path && ( $path === $home_path || str_starts_with( $path, $home_path . '/' ) ) ) {
			$path = substr( $path, strlen( $home_path ) );
		}

		return trim( $path, '/' );
	}

	/**
	 * Creates a hierarchical category path using its configured public base.
	 *
	 * @param \WP_Term $term Category term.
	 * @return string Relative static route path.
	 */
	private function get_category_path( \WP_Term $term ): string {
		$ancestor_ids = array_reverse( get_ancestors( $term->term_id, 'category', 'taxonomy' ) );
		$slugs        = array();
		foreach ( $ancestor_ids as $ancestor_id ) {
			$ancestor = get_term( $ancestor_id, 'category' );
			if ( $ancestor instanceof \WP_Term ) {
				$slugs[] = $ancestor->slug;
			}
		}
		$slugs[] = $term->slug;

		return $this->get_term_base_path( 'category_base', 'category', implode( '/', $slugs ) );
	}

	/**
	 * Adds a configured taxonomy base to a term's relative path.
	 *
	 * @param string $option_name WordPress option containing a custom base.
	 * @param string $default_base Default static route base.
	 * @param string $term_path    Term slug or nested term path.
	 * @return string Relative static route path.
	 */
	private function get_term_base_path( string $option_name, string $default_base, string $term_path ): string {
		$base = trim( (string) get_option( $option_name ), '/' );
		if ( '' === $base ) {
			$base = $default_base;
		}

		return trim( $base . '/' . $term_path, '/' );
	}
}
