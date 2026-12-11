<?php
/**
 * The `.staticberg/taxonomies.json` source file.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Parses and serializes categories and tags.
 *
 * A term is `array{slug: string, name: string, description: string, parent: string}`; `parent` is
 * the slug of another category and is always empty for tags. Slugs identify terms.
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
	 * @return array{categories: array<int, array<string, string>>, tags: array<int, array<string, string>>} Terms in file order.
	 * @throws SourceException With code `invalid_file` or `missing_reference` when terms are malformed, duplicated, or have a bad parent.
	 */
	public static function parse( string $json ): array {
		$data = SourceJson::decode( $json, self::PATH );
		SourceFields::assert_keys( $data, array( 'categories', 'tags' ), self::PATH );

		$categories = self::parse_terms( $data['categories'] ?? array(), true );
		$tags       = self::parse_terms( $data['tags'] ?? array(), false );
		self::assert_parents( $categories );

		return array(
			'categories' => $categories,
			'tags'       => $tags,
		);
	}

	/**
	 * Serializes terms sorted by slug, omitting empty descriptions and parents.
	 *
	 * @param array<int, array<string, string>> $categories Category terms.
	 * @param array<int, array<string, string>> $tags       Tag terms.
	 * @return string File contents.
	 */
	public static function serialize( array $categories, array $tags ): string {
		$data = array();
		foreach ( array(
			'categories' => $categories,
			'tags'       => $tags,
		) as $key => $terms ) {
			usort( $terms, static fn( array $a, array $b ): int => strcmp( $a['slug'], $b['slug'] ) );
			$data[ $key ] = array_map( static fn( array $term ): array => array_filter( $term, static fn( string $value ): bool => '' !== $value ), $terms );
		}

		return SourceJson::encode( array_filter( $data ) );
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
			throw SourceException::create( 'invalid_file', __( 'Categories and tags must be lists.', 'staticberg' ), self::PATH );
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
	 * @param array<int, array<string, string>> $categories Normalized categories.
	 * @throws SourceException With code `missing_reference` or `invalid_file` for an unknown parent or a cycle.
	 */
	private static function assert_parents( array $categories ): void {
		$parents = array_column( $categories, 'parent', 'slug' );
		foreach ( $parents as $slug => $parent ) {
			if ( '' !== $parent && ! isset( $parents[ $parent ] ) ) {
				throw SourceException::create(
					'missing_reference',
					sprintf(
						/* translators: 1: category slug, 2: parent slug. */
						__( 'The category "%1$s" has an unknown parent "%2$s".', 'staticberg' ),
						$slug,
						$parent
					),
					self::PATH
				);
			}
			// Following parents for more steps than there are categories can only happen in a loop.
			$cursor = (string) $slug;
			for ( $step = 0; '' !== $cursor; ++$step ) {
				if ( $step > count( $parents ) ) {
					throw SourceException::create(
						'invalid_file',
						sprintf(
							/* translators: %s: category slug. */
							__( 'The category "%s" is its own ancestor.', 'staticberg' ),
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
