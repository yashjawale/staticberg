<?php
/**
 * Maps WordPress query-style public routes to stable static paths.
 *
 * @package Staticberg
 */

namespace Staticberg;

/**
 * Resolves query-string routes that cannot be represented by a static host.
 */
final class QueryRouteMapper {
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
			if ( (int) get_option( 'page_on_front' ) === $page_id ) {
				return '';
			}
			$page_path = get_page_uri( $page );
			return is_string( $page_path ) ? trim( $page_path, '/' ) : null;
		}

		if ( isset( $query['p'] ) ) {
			$post = get_post( absint( $query['p'] ) );
			return $post instanceof \WP_Post && 'post' === $post->post_type && 'publish' === $post->post_status && '' === $post->post_password
				? trim( $post->post_name, '/' )
				: null;
		}

		if ( isset( $query['cat'] ) ) {
			$term = get_term( absint( $query['cat'] ), 'category' );
			return $term instanceof \WP_Term ? $this->get_category_path( $term ) : null;
		}

		if ( isset( $query['tag_id'] ) ) {
			$term = get_term( absint( $query['tag_id'] ), 'post_tag' );
			return $term instanceof \WP_Term ? $this->get_term_base_path( 'tag_base', 'tag', $term->slug ) : null;
		}

		if ( isset( $query['tag'] ) && is_string( $query['tag'] ) ) {
			$term = get_term_by( 'slug', sanitize_title( $query['tag'] ), 'post_tag' );
			return $term instanceof \WP_Term ? $this->get_term_base_path( 'tag_base', 'tag', $term->slug ) : null;
		}

		return null;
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
