<?php
/**
 * The `.staticberg/patterns.json` source file.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Parses and serializes patterns and their categories.
 *
 * A pattern is `array{slug: string, title: string, description: string, sync: string, categories: string[], content: string}`.
 * `sync` is `synced` (the default) or `unsynced`. A partially synced pattern is a synced one whose
 * markup declares overridable blocks, so it needs no field of its own. `content` is exact block markup.
 * A category is `array{slug: string, name: string, description: string}`.
 */
final class PatternsDocument {
	/**
	 * Source path of the file.
	 *
	 * @var string
	 */
	public const PATH = '.staticberg/patterns.json';

	/**
	 * Values of `sync`.
	 *
	 * @var string[]
	 */
	public const SYNC_STATUSES = array( 'synced', 'unsynced' );

	/**
	 * Parses and validates the file.
	 *
	 * @param string $json File contents.
	 * @return array{categories: array<int, array<string, string>>, patterns: array<int, array<string, mixed>>} Entries in file order.
	 * @throws SourceException With code `invalid_file` or `missing_reference` when an entry is malformed, duplicated, or names an undefined category.
	 */
	public static function parse( string $json ): array {
		$data = SourceJson::decode( $json, self::PATH );
		SourceFields::assert_keys( $data, array( 'categories', 'patterns' ), self::PATH );

		$categories = array();
		foreach ( SourceFields::entries( $data, 'categories', self::PATH ) as $entry ) {
			SourceFields::assert_keys( $entry, array( 'slug', 'name', 'description' ), self::PATH );
			$slug = SourceFields::slug( $entry, self::PATH );
			SourceFields::assert_unique( $categories, $slug, self::PATH );
			$categories[ $slug ] = array(
				'slug'        => $slug,
				'name'        => SourceFields::string( $entry, 'name', self::PATH, true ),
				'description' => SourceFields::string( $entry, 'description', self::PATH ),
			);
		}

		$patterns = array();
		foreach ( SourceFields::entries( $data, 'patterns', self::PATH ) as $entry ) {
			SourceFields::assert_keys( $entry, array( 'slug', 'title', 'description', 'sync', 'categories', 'content' ), self::PATH );
			$slug = SourceFields::slug( $entry, self::PATH );
			SourceFields::assert_unique( $patterns, $slug, self::PATH );
			$sync = '' === SourceFields::string( $entry, 'sync', self::PATH ) ? 'synced' : SourceFields::string( $entry, 'sync', self::PATH );
			if ( ! in_array( $sync, self::SYNC_STATUSES, true ) ) {
				throw SourceException::create(
					'invalid_file',
					sprintf(
						/* translators: %s: pattern slug. */
						__( 'The "sync" of the pattern "%s" must be "synced" or "unsynced".', 'staticberg' ),
						$slug
					),
					self::PATH
				);
			}
			$used = SourceFields::string_list( $entry, 'categories', self::PATH );
			foreach ( array_diff( $used, array_keys( $categories ) ) as $missing ) {
				throw SourceException::create(
					'missing_reference',
					sprintf(
						/* translators: 1: pattern slug, 2: category slug. */
						__( 'The pattern "%1$s" uses the category "%2$s", which is not defined in "categories".', 'staticberg' ),
						$slug,
						$missing
					),
					self::PATH
				);
			}
			$patterns[ $slug ] = array(
				'slug'        => $slug,
				'title'       => SourceFields::string( $entry, 'title', self::PATH, true ),
				'description' => SourceFields::string( $entry, 'description', self::PATH ),
				'sync'        => $sync,
				'categories'  => $used,
				'content'     => SourceFields::string( $entry, 'content', self::PATH ),
			);
		}

		return array(
			'categories' => array_values( $categories ),
			'patterns'   => array_values( $patterns ),
		);
	}

	/**
	 * Serializes entries sorted by slug, omitting empty optional fields.
	 *
	 * @param array<int, array<string, string>> $categories Categories.
	 * @param array<int, array<string, mixed>>  $patterns   Patterns.
	 * @return string File contents, or an empty string when there is nothing to record and the file should not exist.
	 */
	public static function serialize( array $categories, array $patterns ): string {
		if ( array() === $categories && array() === $patterns ) {
			return '';
		}

		usort( $categories, static fn( array $a, array $b ): int => strcmp( $a['slug'], $b['slug'] ) );
		usort( $patterns, static fn( array $a, array $b ): int => strcmp( $a['slug'], $b['slug'] ) );
		$strip = static fn( array $entry ): array => array_filter( $entry, static fn( mixed $value ): bool => array() !== $value && '' !== $value );

		return SourceJson::encode(
			array_filter(
				array(
					'categories' => array_map( $strip, $categories ),
					'patterns'   => array_map(
						static function ( array $pattern ) use ( $strip ): array {
							sort( $pattern['categories'], SORT_STRING );
							return $strip( $pattern );
						},
						$patterns
					),
				)
			)
		);
	}
}
