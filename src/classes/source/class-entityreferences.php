<?php
/**
 * Converts references to other site entities in block markup between WordPress and portable source.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Replaces database IDs that point at patterns, navigation menus, pages, posts, and terms with `kind:key` references, and back.
 *
 * A portable reference names the entity by how source identifies it, never by ID:
 *
 * - `pattern:<slug>` and `navigation:<slug>`: a `wp_block` or `wp_navigation` record, by slug.
 * - `page:<path>` and `post:<slug>`: published content, by its source path.
 * - `category:<slug>` and `tag:<slug>`: a term, by slug.
 *
 * Only these block attributes are known to hold such an ID:
 *
 * - `core/block` `ref` (a pattern) and `core/navigation` `ref`.
 * - `core/page-list` `parentPageID`.
 * - `id` of `core/navigation-link` and `core/navigation-submenu`, whose `kind` and `type` attributes say what it points at.
 *
 * As with media references, edits are text substitutions on the block delimiter, never a parse and re-serialize.
 */
final class EntityReferences {
	/**
	 * Kinds of entity a reference can name.
	 *
	 * @var string[]
	 */
	public const KINDS = array( 'pattern', 'navigation', 'page', 'post', 'category', 'tag' );

	/**
	 * Finds database IDs that point at entities source can reference.
	 *
	 * @param string $content Block markup.
	 * @return array<int, array{kind: string, id: int}> Unique kind and ID pairs in document order.
	 */
	public static function find_ids( string $content ): array {
		$found = array();
		foreach ( BlockComments::find( $content ) as $block ) {
			foreach ( self::slots( $block['name'], $block['attributes'] ) as $slot ) {
				if ( null !== $slot['kind'] && is_int( $block['attributes'][ $slot['key'] ] ) ) {
					$found[ $slot['kind'] . ':' . $block['attributes'][ $slot['key'] ] ] = array(
						'kind' => $slot['kind'],
						'id'   => $block['attributes'][ $slot['key'] ],
					);
				}
			}
		}

		return array_values( $found );
	}

	/**
	 * Finds references written in portable form.
	 *
	 * @param string $content Portable block markup.
	 * @return string[] Unique references such as `page:docs/install`, each of which must name an entity in source.
	 */
	public static function find_portable( string $content ): array {
		$found = array();
		foreach ( BlockComments::find( $content ) as $block ) {
			foreach ( self::slots( $block['name'], $block['attributes'] ) as $slot ) {
				$value = $block['attributes'][ $slot['key'] ];
				if ( is_string( $value ) && self::is_reference( $value ) ) {
					$found[ $value ] = $value;
				}
			}
		}

		return array_values( $found );
	}

	/**
	 * Lists references to entities that source cannot name, such as a menu link to a custom post type.
	 *
	 * @param string $content Block markup.
	 * @return array<int, array{block: string, key: string}> Block name and attribute, in document order.
	 */
	public static function find_unsupported( string $content ): array {
		$found = array();
		foreach ( BlockComments::find( $content ) as $block ) {
			foreach ( self::slots( $block['name'], $block['attributes'] ) as $slot ) {
				// A string value is already portable, so only a database ID can be unsupported.
				if ( null === $slot['kind'] && is_int( $block['attributes'][ $slot['key'] ] ) ) {
					$found[ $block['name'] . '.' . $slot['key'] ] = array(
						'block' => $block['name'],
						'key'   => $slot['key'],
					);
				}
			}
		}

		return array_values( $found );
	}

	/**
	 * Replaces database IDs with portable references.
	 *
	 * IDs missing from the maps are left unchanged, so callers check {@see self::find_ids()} first.
	 *
	 * @param string                           $content Block markup.
	 * @param array<string, array<int,string>> $maps    Source key of each entity, by kind and database ID.
	 * @return string Portable block markup.
	 */
	public static function to_portable( string $content, array $maps ): string {
		return (string) preg_replace_callback(
			BlockComments::DELIMITER,
			static function ( array $block ) use ( $maps ): string {
				$attributes = json_decode( $block['attrs'], true );
				if ( ! is_array( $attributes ) ) {
					return $block[0];
				}
				$attrs = $block['attrs'];
				foreach ( self::slots( BlockComments::qualify( $block['name'] ), $attributes ) as $slot ) {
					$id = $attributes[ $slot['key'] ];
					if ( null === $slot['kind'] || ! is_int( $id ) || ! isset( $maps[ $slot['kind'] ][ $id ] ) ) {
						continue;
					}
					$replacement = '"' . $slot['key'] . '":' . self::json_string( $slot['kind'] . ':' . $maps[ $slot['kind'] ][ $id ] );
					$attrs       = (string) preg_replace_callback(
						'/"' . preg_quote( $slot['key'], '/' ) . '"\s*:\s*' . $id . '(?![\d.])/',
						static fn(): string => $replacement,
						$attrs,
						1
					);
				}

				return str_replace( $block['attrs'], $attrs, $block[0] );
			},
			$content
		);
	}

	/**
	 * Replaces portable references with database IDs.
	 *
	 * @param string             $content Portable block markup.
	 * @param array<string, int> $ids     Database ID by reference, such as `page:about`.
	 * @return string Block markup for the importing site; references missing from the map are left unchanged.
	 */
	public static function to_wordpress( string $content, array $ids ): string {
		return (string) preg_replace_callback(
			BlockComments::DELIMITER,
			static function ( array $block ) use ( $ids ): string {
				$attributes = json_decode( $block['attrs'], true );
				if ( ! is_array( $attributes ) ) {
					return $block[0];
				}
				$attrs = $block['attrs'];
				foreach ( self::slots( BlockComments::qualify( $block['name'] ), $attributes ) as $slot ) {
					$value = $attributes[ $slot['key'] ];
					if ( ! is_string( $value ) || ! isset( $ids[ $value ] ) ) {
						continue;
					}
					$replacement = '"' . $slot['key'] . '":' . $ids[ $value ];
					$attrs       = (string) preg_replace_callback(
						'/"' . preg_quote( $slot['key'], '/' ) . '"\s*:\s*"(?:[^"\\\\]|\\\\.)*"/',
						static fn(): string => $replacement,
						$attrs,
						1
					);
				}

				return str_replace( $block['attrs'], $attrs, $block[0] );
			},
			$content
		);
	}

	/**
	 * Tells whether a string is a portable reference.
	 *
	 * @param string $value Attribute value.
	 * @return bool Whether it starts with a known kind and a colon.
	 */
	private static function is_reference( string $value ): bool {
		$parts = explode( ':', $value, 2 );

		return 2 === count( $parts ) && '' !== $parts[1] && in_array( $parts[0], self::KINDS, true );
	}

	/**
	 * Lists the attributes of a block that point at another entity.
	 *
	 * @param string               $name       Qualified block name.
	 * @param array<string, mixed> $attributes Decoded block attributes.
	 * @return array<int, array{key: string, kind: string|null}> Attribute name and the kind of entity it names, or null for an entity source cannot name.
	 */
	private static function slots( string $name, array $attributes ): array {
		$slots = array();
		switch ( $name ) {
			case 'core/block':
				$slots[] = array(
					'key'  => 'ref',
					'kind' => 'pattern',
				);
				break;
			case 'core/navigation':
				$slots[] = array(
					'key'  => 'ref',
					'kind' => 'navigation',
				);
				break;
			case 'core/page-list':
				$slots[] = array(
					'key'  => 'parentPageID',
					'kind' => 'page',
				);
				break;
			case 'core/navigation-link':
			case 'core/navigation-submenu':
				$slots[] = array(
					'key'  => 'id',
					'kind' => self::link_kind( $attributes ),
				);
				break;
		}

		return array_values( array_filter( $slots, static fn( array $slot ): bool => isset( $attributes[ $slot['key'] ] ) && ! in_array( $attributes[ $slot['key'] ], array( 0, '', null ), true ) ) );
	}

	/**
	 * Says which kind of entity a menu link points at.
	 *
	 * @param array<string, mixed> $attributes Decoded attributes of a navigation link.
	 * @return string|null Reference kind, or null for a link to something else such as a custom post type.
	 */
	private static function link_kind( array $attributes ): ?string {
		$kind = $attributes['kind'] ?? '';
		$type = $attributes['type'] ?? '';
		if ( 'post-type' === $kind ) {
			return array(
				'page' => 'page',
				'post' => 'post',
			)[ $type ] ?? null;
		}
		if ( 'taxonomy' === $kind ) {
			return array(
				'category' => 'category',
				'tag'      => 'tag',
			)[ $type ] ?? null;
		}

		return null;
	}

	/**
	 * Encodes a string as JSON the way block attributes are written, keeping slashes and non-ASCII text readable.
	 *
	 * @param string $value Text.
	 * @return string JSON string literal.
	 */
	private static function json_string( string $value ): string {
		return (string) json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Must run without WordPress and match how block attributes are serialized.
	}
}
