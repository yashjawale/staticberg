<?php
/**
 * Strict readers for decoded YAML and JSON source data.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Checks decoded source data so a typo or wrong type is reported instead of silently ignored.
 */
final class SourceFields {
	/**
	 * Rejects keys the format does not define.
	 *
	 * @param array<string, mixed> $data      Decoded mapping.
	 * @param string[]             $allowed   Keys the format defines here.
	 * @param string               $file_path Source path for diagnostics.
	 * @throws SourceException With code `invalid_file` when an unknown key is present.
	 */
	public static function assert_keys( array $data, array $allowed, string $file_path ): void {
		$unknown = array_diff( array_map( 'strval', array_keys( $data ) ), $allowed );
		if ( array() !== $unknown ) {
			throw SourceException::create(
				'invalid_file',
				sprintf(
					/* translators: %s: key name. */
					__( 'The key "%s" is not supported.', 'staticberg' ),
					(string) reset( $unknown )
				),
				$file_path
			);
		}
	}

	/**
	 * Reads a string field, which YAML or JSON may have parsed as another type.
	 *
	 * @param array<string, mixed> $data      Decoded mapping.
	 * @param string               $key       Field name.
	 * @param string               $file_path Source path for diagnostics.
	 * @param bool                 $required  Whether the field must be present and non-empty.
	 * @return string Field value, or an empty string when absent.
	 * @throws SourceException With code `invalid_file` when the field has the wrong type or is missing.
	 */
	public static function string( array $data, string $key, string $file_path, bool $required = false ): string {
		$value = $data[ $key ] ?? '';
		if ( ! is_string( $value ) || ( $required && '' === trim( $value ) ) ) {
			throw SourceException::create(
				'invalid_file',
				$required
					? sprintf(
						/* translators: %s: field name. */
						__( 'The "%s" field is required and must be a non-empty string.', 'staticberg' ),
						$key
					)
					: sprintf(
						/* translators: %s: field name. */
						__( 'The "%s" field must be a string; quote values that YAML would read as numbers or booleans.', 'staticberg' ),
						$key
					),
				$file_path
			);
		}

		return $value;
	}

	/**
	 * Reads an integer field.
	 *
	 * @param array<string, mixed> $data      Decoded mapping.
	 * @param string               $key       Field name.
	 * @param string               $file_path Source path for diagnostics.
	 * @param int                  $fallback  Value used when the field is absent.
	 * @return int Field value.
	 * @throws SourceException With code `invalid_file` when the field is not an integer.
	 */
	public static function int( array $data, string $key, string $file_path, int $fallback ): int {
		$value = $data[ $key ] ?? $fallback;
		if ( ! is_int( $value ) ) {
			throw SourceException::create(
				'invalid_file',
				sprintf(
					/* translators: %s: field name. */
					__( 'The "%s" field must be an integer.', 'staticberg' ),
					$key
				),
				$file_path
			);
		}

		return $value;
	}

	/**
	 * Reads a list of non-empty strings.
	 *
	 * @param array<string, mixed> $data      Decoded mapping.
	 * @param string               $key       Field name.
	 * @param string               $file_path Source path for diagnostics.
	 * @return string[] Unique values in source order; empty when absent.
	 * @throws SourceException With code `invalid_file` when the field is not a list of non-empty strings.
	 */
	public static function string_list( array $data, string $key, string $file_path ): array {
		$value = $data[ $key ] ?? array();
		if ( ! is_array( $value ) || ! array_is_list( $value ) || array() !== array_filter( $value, static fn( mixed $item ): bool => ! is_string( $item ) || '' === $item ) ) {
			throw SourceException::create(
				'invalid_file',
				sprintf(
					/* translators: %s: field name. */
					__( 'The "%s" field must be a list of non-empty strings.', 'staticberg' ),
					$key
				),
				$file_path
			);
		}

		return array_values( array_unique( $value ) );
	}

	/**
	 * Reads a nested mapping.
	 *
	 * @param array<string, mixed> $data      Decoded mapping.
	 * @param string               $key       Field name.
	 * @param string               $file_path Source path for diagnostics.
	 * @return array<string, mixed> The nested mapping; empty when absent.
	 * @throws SourceException With code `invalid_file` when the field is not a mapping.
	 */
	public static function mapping( array $data, string $key, string $file_path ): array {
		$value = $data[ $key ] ?? array();
		if ( ! is_array( $value ) || ( array() !== $value && array_is_list( $value ) ) ) {
			throw SourceException::create(
				'invalid_file',
				sprintf(
					/* translators: %s: field name. */
					__( 'The "%s" field must be an object.', 'staticberg' ),
					$key
				),
				$file_path
			);
		}

		return $value;
	}
}
