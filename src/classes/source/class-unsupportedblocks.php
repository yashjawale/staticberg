<?php
/**
 * Detects block attributes that reference database entities source cannot represent yet.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Finds block references that would silently break after import.
 */
final class UnsupportedBlocks {
	/**
	 * Block attributes (dot-separated for nested values) that store database IDs of entities source does not carry.
	 *
	 * References to patterns, menus, pages, posts, and terms are portable (see {@see EntityReferences}), and so
	 * are media (see {@see MediaReferences}).
	 *
	 * @var array<string, string[]>
	 */
	private const REFERENCES = array(
		// Source has no users, so an author filter cannot be carried.
		'core/latest-posts' => array( 'selectedAuthor' ),
		'core/query'        => array( 'query.author' ),
	);

	/**
	 * Lists unsupported references used by block markup.
	 *
	 * @param string $content Block markup.
	 * @return string[] Plain-text problems, one per block and attribute, without duplicates.
	 */
	public static function find( string $content ): array {
		$problems = array();
		foreach ( BlockComments::find( $content ) as $block ) {
			foreach ( self::REFERENCES[ $block['name'] ] ?? array() as $path ) {
				if ( self::has_value( $block['attributes'], explode( '.', $path ) ) ) {
					$problems[] = sprintf(
						/* translators: 1: block name, 2: attribute name. */
						__( 'The %1$s block uses "%2$s", a reference to site data that source cannot represent yet.', 'staticberg' ),
						$block['name'],
						$path
					);
				}
			}
		}

		foreach ( EntityReferences::find_unsupported( $content ) as $reference ) {
			$problems[] = sprintf(
				/* translators: 1: block name, 2: attribute name. */
				__( 'The %1$s block uses "%2$s" to point at an item that is not a page, post, category, or tag, which source cannot represent yet.', 'staticberg' ),
				$reference['block'],
				$reference['key']
			);
		}

		return array_values( array_unique( $problems ) );
	}

	/**
	 * Checks for a non-empty value at a nested attribute path.
	 *
	 * @param array<string, mixed> $attributes Decoded block attributes.
	 * @param string[]             $path       Attribute names from outermost to innermost.
	 * @return bool Whether the path holds a non-empty value.
	 */
	private static function has_value( array $attributes, array $path ): bool {
		$value = $attributes;
		foreach ( $path as $segment ) {
			if ( ! is_array( $value ) || ! array_key_exists( $segment, $value ) ) {
				return false;
			}
			$value = $value[ $segment ];
		}

		return ! empty( $value );
	}
}
