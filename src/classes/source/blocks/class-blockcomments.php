<?php
/**
 * Locates block comment delimiters that carry JSON attributes.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Shared reader and rewriter for `<!-- wp:name {"attr":"value"} -->` delimiters, without parsing the whole block tree.
 */
final class BlockComments {
	/**
	 * A delimiter with attributes. Attribute JSON never contains "-->" because WordPress escapes "--".
	 *
	 * @var string
	 */
	public const DELIMITER = '#<!-- wp:(?<name>[a-z][a-z0-9-]*(?:/[a-z][a-z0-9-]*)?) (?<attrs>\{.*?\})\s+/?-->#s';

	/**
	 * Adds the implicit `core/` namespace to a block name.
	 *
	 * @param string $name Block name as written in the delimiter.
	 * @return string Namespaced block name.
	 */
	public static function qualify( string $name ): string {
		return str_contains( $name, '/' ) ? $name : 'core/' . $name;
	}

	/**
	 * Lists the delimiters that carry attributes.
	 *
	 * @param string $content Block markup.
	 * @return array<int, array{name: string, attributes: array<string, mixed>}> Namespaced block name and decoded attributes, in document order.
	 */
	public static function find( string $content ): array {
		$blocks = array();
		preg_match_all( self::DELIMITER, $content, $matches, PREG_SET_ORDER );
		foreach ( $matches as $match ) {
			$attributes = json_decode( $match['attrs'], true );
			if ( is_array( $attributes ) ) {
				$blocks[] = array(
					'name'       => self::qualify( $match['name'] ),
					'attributes' => $attributes,
				);
			}
		}

		return $blocks;
	}

	/**
	 * Replaces the attribute values a locator names, leaving everything else in the content as written.
	 *
	 * Only the top-level attribute that holds a converted value is re-encoded, the way WordPress encodes it (see
	 * {@see BlockAttributes}); the rest of the comment, and the markup around it, is untouched.
	 *
	 * @param string   $content Block markup.
	 * @param callable $locate  Receives the qualified block name and decoded attributes; returns the locations to consider, each `array{path: array<int, string|int>, value: mixed, kind?: string|null, string?: bool}`. `string` says the new value must be written as a string when it is an integer.
	 * @param callable $convert Receives a location's kind (null when it has none) and value; returns the new value, or null to keep it.
	 * @return string The markup with only the attributes that changed re-encoded.
	 */
	public static function rewrite( string $content, callable $locate, callable $convert ): string {
		return (string) preg_replace_callback(
			self::DELIMITER,
			static function ( array $block ) use ( $locate, $convert ): string {
				$attributes = json_decode( $block['attrs'], true );
				if ( ! is_array( $attributes ) ) {
					return $block[0];
				}
				// Changes grouped by top-level attribute, which is the unit that gets re-encoded.
				$changes = array();
				foreach ( $locate( self::qualify( $block['name'] ), $attributes ) as $location ) {
					$value = $convert( $location['kind'] ?? null, $location['value'] );
					if ( is_int( $value ) && ( $location['string'] ?? false ) ) {
						$value = (string) $value;
					}
					if ( null !== $value ) {
						$path              = $location['path'];
						$key               = (string) array_shift( $path );
						$changes[ $key ][] = array(
							'path'  => $path,
							'value' => $value,
						);
					}
				}
				$attrs = $block['attrs'];
				foreach ( $changes as $key => $key_changes ) {
					$attrs = BlockAttributes::set( $attrs, $key, $key_changes );
				}

				return str_replace( $block['attrs'], $attrs, $block[0] );
			},
			$content
		);
	}
}
