<?php
/**
 * Locates block comment delimiters that carry JSON attributes.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Shared reader for `<!-- wp:name {"attr":"value"} -->` delimiters, without parsing the whole block tree.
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
}
