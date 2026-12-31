<?php
/**
 * The `.staticberg/taxonomies.json` source file.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Parses and serializes categories, tags, and the terms of custom taxonomies.
 *
 * A term is `array{slug: string, name: string, description: string, parent: string}`; `parent` is
 * the slug of another term of the same taxonomy and is always empty for tags. Slugs identify terms.
 */
final class TaxonomiesDocument {
	/**
	 * Source path of the file.
	 *
	 * @var string
	 */
	public const PATH = '.staticberg/taxonomies.json';

	/**
	 * Parses and validates the file.
	 *
	 * @param string $json File contents.
	 * @return array{categories: array<int, array<string, string>>, tags: array<int, array<string, string>>, taxonomies: array<string, array<int, array<string, string>>>} Terms in file order, those of custom taxonomies by taxonomy.
	 * @throws SourceException With code `invalid_file` or `missing_reference` when terms are malformed, duplicated, or have a bad parent.
	 */
	public static function parse( string $json ): array {
		$data = SourceJson::decode( $json, self::PATH );
		SourceFields::assert_keys( $data, array( 'categories', 'tags', 'taxonomies' ), self::PATH );

		$categories = self::parse_terms( $data['categories'] ?? array(), true );
		$tags       = self::parse_terms( $data['tags'] ?? array(), false );
		self::assert_parents( $categories );

		$taxonomies = array();
		foreach ( SourceFields::mapping( $data, 'taxonomies', self::PATH ) as $taxonomy => $terms ) {
			$taxonomy = (string) $taxonomy;
			if ( ! SourceFields::is_type_name( $taxonomy ) || in_array( $taxonomy, array( 'category', 'post_tag' ), true ) ) {
				/* translators: %s: taxonomy name. */
				throw SourceException::create( 'invalid_file', sprintf( __( '"%s" cannot be listed under "taxonomies"; use custom taxonomy names, and "categories" and "tags" for the built-in ones.', 'staticberg' ), $taxonomy ), self::PATH );
			}
			$taxonomies[ $taxonomy ] = self::parse_terms( $terms, true );
			self::assert_parents( $taxonomies[ $taxonomy ] );
		}

		return array(
			'categories' => $categories,
			'tags'       => $tags,
			'taxonomies' => $taxonomies,
		);
	}

	/**
	 * Serializes terms sorted by slug, omitting empty descriptions and parents, and empty taxonomies.
	 *
	 * @param array<int, array<string, string>>                $categories Category terms.
	 * @param array<int, array<string, string>>                $tags       Tag terms.
	 * @param array<string, array<int, array<string, string>>> $taxonomies Terms of custom taxonomies, by taxonomy.
	 * @return string File contents.
	 */
	public static function serialize( array $categories, array $tags, array $taxonomies = array() ): string {
		ksort( $taxonomies, SORT_STRING );
		$data = array(
			'categories' => self::normalize( $categories ),
			'tags'       => self::normalize( $tags ),
			'taxonomies' => array_filter( array_map( array( self::class, 'normalize' ), $taxonomies ) ),
		);

		return SourceJson::encode( array_filter( $data ) );
	}

	/**
	 * Orders one list of terms and drops their empty fields.
	 *
	 * @param array<int, array<string, string>> $terms Terms.
	 * @return array<int, array<string, string>> Terms in slug order.
	 */
	private static function normalize( array $terms ): array {
		usort( $terms, static fn( array $a, array $b ): int => strcmp( $a['slug'], $b['slug'] ) );

		return array_map( static fn( array $term ): array => array_filter( $term, static fn( string $value ): bool => '' !== $value ), $terms );
	}

	/**
	 * Validates one list of terms.
	 *
	 * @param mixed $terms        Decoded list.
	 * @param bool  $hierarchical Whether terms may have a parent.
	 * @return array<int, array<string, string>> Normalized terms.
	 * @throws SourceException With code `invalid_file` when a term is malformed or a slug repeats.
	 */
	private static function parse_terms( mixed $terms, bool $hierarchical ): array {
		if ( ! is_array( $terms ) || ! array_is_list( $terms ) ) {
			throw SourceException::create( 'invalid_file', __( 'The terms of each taxonomy must be a list.', 'staticberg' ), self::PATH );
		}

		$result = array();
		foreach ( $terms as $term ) {
			if ( ! is_array( $term ) ) {
				throw SourceException::create( 'invalid_file', __( 'Each term must be an object.', 'staticberg' ), self::PATH );
			}
			SourceFields::assert_keys( $term, $hierarchical ? array( 'slug', 'name', 'description', 'parent' ) : array( 'slug', 'name', 'description' ), self::PATH );
			$slug = SourceFields::string( $term, 'slug', self::PATH, true );
			if ( isset( $result[ $slug ] ) ) {
				throw SourceException::create(
					'invalid_file',
					sprintf(
						/* translators: %s: term slug. */
						__( 'The term slug "%s" is used twice in the same taxonomy.', 'staticberg' ),
						$slug
					),
					self::PATH
				);
			}
			$result[ $slug ] = array(
				'slug'        => $slug,
				'name'        => SourceFields::string( $term, 'name', self::PATH, true ),
				'description' => SourceFields::string( $term, 'description', self::PATH ),
				'parent'      => SourceFields::string( $term, 'parent', self::PATH ),
			);
		}

		return array_values( $result );
	}

	/**
	 * Checks that every parent exists and that parents never loop.
	 *
	 * @param array<int, array<string, string>> $terms Normalized terms of one taxonomy.
	 * @throws SourceException With code `missing_reference` or `invalid_file` for an unknown parent or a cycle.
	 */
	private static function assert_parents( array $terms ): void {
		$parents = array_column( $terms, 'parent', 'slug' );
		foreach ( $parents as $slug => $parent ) {
			if ( '' !== $parent && ! isset( $parents[ $parent ] ) ) {
				throw SourceException::create(
					'missing_reference',
					sprintf(
						/* translators: 1: term slug, 2: parent slug. */
						__( 'The term "%1$s" has an unknown parent "%2$s".', 'staticberg' ),
						$slug,
						$parent
					),
					self::PATH
				);
			}
			// Following parents for more steps than there are terms can only happen in a loop.
			$cursor = (string) $slug;
			for ( $step = 0; '' !== $cursor; ++$step ) {
				if ( $step > count( $parents ) ) {
					throw SourceException::create(
						'invalid_file',
						sprintf(
							/* translators: %s: term slug. */
							__( 'The term "%s" is its own ancestor.', 'staticberg' ),
							$slug
						),
						self::PATH
					);
				}
				$cursor = $parents[ $cursor ];
			}
		}
	}
}
