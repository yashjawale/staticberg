<?php
/**
 * Replaces one attribute value inside the JSON of a block delimiter.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Edits a single top-level attribute of a block delimiter's JSON and leaves the rest of the text as written.
 *
 * Reference conversion must not reformat unrelated attributes, so only the edited attribute is re-encoded,
 * the way WordPress's `serialize_block_attributes()` and the editor's serializer encode it.
 */
final class BlockAttributes {
	/**
	 * Sets values inside one top-level attribute.
	 *
	 * @param string                                                        $attrs   Attribute JSON as written in the delimiter.
	 * @param string                                                        $key     Top-level attribute name.
	 * @param array<int, array{path: array<int, string|int>, value: mixed}> $changes Values to set, each at a path inside the attribute; an empty path replaces the attribute's value.
	 * @return string The JSON with that attribute re-encoded, or unchanged when it cannot be located or encoded.
	 */
	public static function set( string $attrs, string $key, array $changes ): string {
		$span = self::value_span( $attrs, $key );
		if ( null === $span ) {
			return $attrs;
		}
		// Objects stay objects, so an empty `{}` is not re-encoded as a list.
		$value = json_decode( substr( $attrs, $span[0], $span[1] ), false ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Must run without WordPress and keep objects as objects.
		foreach ( $changes as $change ) {
			$value = self::with( $value, $change['path'], $change['value'] );
		}
		$encoded = self::encode( $value );

		return null === $encoded ? $attrs : substr_replace( $attrs, $encoded, $span[0], $span[1] );
	}

	/**
	 * Encodes a value the way WordPress encodes block attributes.
	 *
	 * Mirrors `serialize_block_attributes()`: readable slashes and non-ASCII text, and `--`, `<`, `>`, `&`, and
	 * escaped quotes written as Unicode escapes so the JSON can sit inside an HTML comment.
	 *
	 * @param mixed $value Decoded value.
	 * @return string|null JSON, or null when the value cannot be encoded.
	 */
	public static function encode( mixed $value ): ?string {
		$json = json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Must run without WordPress and match serialize_block_attributes().
		if ( false === $json ) {
			return null;
		}

		return str_replace( array( '--', '<', '>', '&', '\\"' ), array( '\\u002d\\u002d', '\\u003c', '\\u003e', '\\u0026', '\\u0022' ), $json );
	}

	/**
	 * Finds where a top-level attribute's value is written.
	 *
	 * @param string $attrs Attribute JSON object.
	 * @param string $key   Attribute name.
	 * @return array{0: int, 1: int}|null Offset and length of the value; the last occurrence wins, as in `json_decode()`. Null when absent or malformed.
	 */
	public static function value_span( string $attrs, string $key ): ?array {
		$length = strlen( $attrs );
		$at     = self::skip_space( $attrs, 0 );
		if ( $at >= $length || '{' !== $attrs[ $at ] ) {
			return null;
		}
		++$at;
		$found = null;
		while ( true ) {
			$at = self::skip_space( $attrs, $at );
			if ( $at >= $length ) {
				return null;
			}
			if ( '}' === $attrs[ $at ] ) {
				return $found;
			}
			if ( ',' === $attrs[ $at ] ) {
				++$at;
				continue;
			}
			$name_end = '"' === $attrs[ $at ] ? self::skip_string( $attrs, $at ) : null;
			if ( null === $name_end ) {
				return null;
			}
			$name = json_decode( substr( $attrs, $at, $name_end - $at ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Must run without WordPress.
			$at   = self::skip_space( $attrs, $name_end );
			if ( $at >= $length || ':' !== $attrs[ $at ] ) {
				return null;
			}
			$start = self::skip_space( $attrs, $at + 1 );
			$end   = self::skip_value( $attrs, $start );
			if ( null === $end ) {
				return null;
			}
			if ( $name === $key ) {
				$found = array( $start, $end - $start );
			}
			$at = $end;
		}
	}

	/**
	 * Returns a value with one nested value replaced.
	 *
	 * @param mixed                  $node  Decoded JSON, with objects as `\stdClass`.
	 * @param array<int, string|int> $path  Object keys and list indexes leading to the value.
	 * @param mixed                  $value New value.
	 * @return mixed The updated node; a path that does not exist leaves it unchanged.
	 */
	private static function with( mixed $node, array $path, mixed $value ): mixed {
		if ( array() === $path ) {
			return $value;
		}
		$step = array_shift( $path );
		if ( $node instanceof \stdClass && is_string( $step ) && property_exists( $node, $step ) ) {
			$node->$step = self::with( $node->$step, $path, $value );
		} elseif ( is_array( $node ) && array_key_exists( $step, $node ) ) {
			$node[ $step ] = self::with( $node[ $step ], $path, $value );
		}

		return $node;
	}

	/**
	 * Skips whitespace.
	 *
	 * @param string $json Text.
	 * @param int    $at   Offset.
	 * @return int Offset of the next other character, or the length.
	 */
	private static function skip_space( string $json, int $at ): int {
		return $at + strspn( $json, " \t\r\n", $at );
	}

	/**
	 * Skips a JSON string.
	 *
	 * @param string $json Text.
	 * @param int    $at   Offset of the opening quote.
	 * @return int|null Offset after the closing quote, or null when it is unterminated.
	 */
	private static function skip_string( string $json, int $at ): ?int {
		$length = strlen( $json );
		for ( $i = $at + 1; $i < $length; $i++ ) {
			if ( '\\' === $json[ $i ] ) {
				++$i;
			} elseif ( '"' === $json[ $i ] ) {
				return $i + 1;
			}
		}

		return null;
	}

	/**
	 * Skips a JSON value.
	 *
	 * @param string $json Text.
	 * @param int    $at   Offset of the value's first character.
	 * @return int|null Offset after the value, or null when it is malformed.
	 */
	private static function skip_value( string $json, int $at ): ?int {
		$length = strlen( $json );
		if ( $at >= $length ) {
			return null;
		}
		if ( '"' === $json[ $at ] ) {
			return self::skip_string( $json, $at );
		}
		if ( '{' !== $json[ $at ] && '[' !== $json[ $at ] ) {
			// A number, true, false, or null runs until the next delimiter.
			$end = $at + strcspn( $json, ",}] \t\r\n", $at );
			return $end > $at ? $end : null;
		}
		$depth = 0;
		for ( $i = $at; $i < $length; $i++ ) {
			$char = $json[ $i ];
			if ( '"' === $char ) {
				$i = self::skip_string( $json, $i );
				if ( null === $i ) {
					return null;
				}
				--$i;
			} elseif ( '{' === $char || '[' === $char ) {
				++$depth;
			} elseif ( ( '}' === $char || ']' === $char ) && 0 === --$depth ) {
				return $i + 1;
			}
		}

		return null;
	}
}
