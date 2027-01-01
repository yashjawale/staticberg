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
		if ( ! function_exists( 'get_option' ) ) {
			return null;
		}
		// The address of a term whose taxonomy has no query variable of its own: `?taxonomy=genre&term=sci-fi`.
		if ( 2 === count( $query ) && isset( $query['taxonomy'], $query['term'] ) && is_string( $query['term'] ) && in_array( $query['taxonomy'], PublicPostTypes::taxonomies(), true ) ) {
			return $this->get_term_archive_path( get_term_by( 'slug', $query['term'], $query['taxonomy'] ) );
		}
		// The address of a custom post type item that has no query variable of its own: `?post_type=book&p=12`.
		if ( 2 === count( $query ) && isset( $query['post_type'], $query['p'] ) && get_post_type( absint( $query['p'] ) ) === $query['post_type'] ) {
			unset( $query['post_type'] );
		}
		if ( 1 !== count( $query ) ) {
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
			return $this->get_item_path( get_post( absint( $query['p'] ) ) );
		}

		// A custom post type item's address without pretty permalinks, such as `?book=dune`.
		foreach ( PublicPostTypes::custom() as $post_type ) {
			$query_var = get_post_type_object( $post_type )->query_var;
			if ( $query_var && isset( $query[ $query_var ] ) && is_string( $query[ $query_var ] ) ) {
				$item = get_page_by_path( $query[ $query_var ], OBJECT, $post_type );
				// The lookup also finds attachments of that name.
				return $item instanceof \WP_Post && $item->post_type === $post_type ? $this->get_item_path( $item ) : null;
			}
		}

		// A post type archive's address without pretty permalinks.
		if ( isset( $query['post_type'] ) && in_array( $query['post_type'], PublicPostTypes::custom(), true ) ) {
			$archive_url = get_post_type_archive_link( $query['post_type'] );
			return false === $archive_url ? null : $this->get_pretty_permalink_path( $archive_url ) ?? $query['post_type'];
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

		// A custom taxonomy's term without pretty permalinks, such as `?genre=sci-fi`.
		foreach ( PublicPostTypes::taxonomies() as $taxonomy ) {
			$query_var = get_taxonomy( $taxonomy )?->query_var;
			if ( $query_var && isset( $query[ $query_var ] ) && is_string( $query[ $query_var ] ) ) {
				return $this->get_term_archive_path( get_term_by( 'slug', $query[ $query_var ], $taxonomy ) );
			}
		}

		return null;
	}

	/**
	 * Maps the lookup result for a single post, page, or custom post type item to its path.
	 *
	 * @param mixed $post Result of a post lookup, which is not a post when nothing was found.
	 * @return string|null Relative static route path, or null when the item has no exported page.
	 */
	private function get_item_path( mixed $post ): ?string {
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, PublicPostTypes::all(), true ) || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return null;
		}
		if ( 'page' === $post->post_type && 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === (int) $post->ID ) {
			return '';
		}
		$pretty = $this->get_pretty_permalink_path( get_permalink( $post ) );
		if ( null !== $pretty ) {
			return $pretty;
		}
		$slugs = 'post' === $post->post_type ? $post->post_name : (string) get_page_uri( $post );
		// A custom type's slugs are its own, so its name keeps them apart from pages. Documentation addresses
		// follow its source folders instead.
		if ( ! in_array( $post->post_type, array( 'post', 'page', DocsPostType::NAME ), true ) ) {
			$slugs = $post->post_type . '/' . $slugs;
		}

		return $this->decode_slug_path( $slugs );
	}

	/**
	 * Maps a term lookup result to its archive path.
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

		$pretty = $this->get_pretty_permalink_path( $term_url );
		if ( null !== $pretty ) {
			return $pretty;
		}
		// A custom taxonomy's name keeps its terms apart from pages, as a custom post type's name does its items.
		$path = match ( $term->taxonomy ) {
			'category' => $this->get_category_path( $term ),
			'post_tag' => $this->get_term_base_path( 'tag_base', 'tag', $term->slug ),
			default    => $term->taxonomy . '/' . $term->slug,
		};

		return $this->decode_slug_path( $path );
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

		return trim( UrlParser::strip_base_path( rawurldecode( $parts['path'] ?? '/' ), $home['path'] ?? '' ), '/' );
	}

	/**
	 * Creates a hierarchical category path using its configured public base.
	 *
	 * @param \WP_Term $term Category term.
	 * @return string Relative static route path.
	 */
	private function get_category_path( \WP_Term $term ): string {
		$slugs = (string) get_term_parents_list(
			$term->term_id,
			'category',
			array(
				'format' => 'slug',
				'link'   => false,
			)
		);

		return $this->get_term_base_path( 'category_base', 'category', $slugs );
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
