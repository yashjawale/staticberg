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
	 * Says whether a string can name a post type or taxonomy, as `sanitize_key()` leaves it.
	 *
	 * @param string $name Candidate name.
	 * @return bool True for lowercase letters, numbers, hyphens, and underscores.
	 */
	public static function is_type_name( string $name ): bool {
		return 1 === preg_match( '/^[a-z0-9_-]+$/', $name );
	}

	/**
	 * Reads a mapping of custom taxonomy names to lists of non-empty strings.
	 *
	 * @param array<string, mixed> $data      Decoded mapping.
	 * @param string               $key       Field name.
	 * @param string               $file_path Source path for diagnostics.
	 * @return array<string, string[]> Unique values by taxonomy, in source order; empty lists are left out.
	 * @throws SourceException With code `invalid_file` when the field has another shape.
	 */
	public static function term_lists( array $data, string $key, string $file_path ): array {
		$lists = array();
		foreach ( self::mapping( $data, $key, $file_path ) as $taxonomy => $values ) {
			$taxonomy = (string) $taxonomy;
			// Categories and tags have fields of their own.
			if ( ! self::is_type_name( $taxonomy ) || in_array( $taxonomy, array( 'category', 'post_tag' ), true ) ) {
				throw SourceException::create(
					'invalid_file',
					sprintf(
						/* translators: 1: field name, 2: taxonomy name. */
						__( 'The "%1$s" field cannot list the taxonomy "%2$s"; use custom taxonomy names, and "categories" and "tags" for the built-in ones.', 'staticberg' ),
						$key,
						$taxonomy
					),
					$file_path
				);
			}
			$values = self::string_list( array( $taxonomy => $values ), $taxonomy, $file_path );
			if ( array() !== $values ) {
				$lists[ $taxonomy ] = $values;
			}
		}

		return $lists;
	}

	/**
	 * Reads a mapping of names to values of any shape but null, which an unfinished line in YAML gives.
	 *
	 * @param array<string, mixed> $data      Decoded mapping.
	 * @param string               $key       Field name.
	 * @param string               $file_path Source path for diagnostics.
	 * @return array<string, mixed> The values by name; empty when absent.
	 * @throws SourceException With code `invalid_file` when the field is not a mapping or a value is missing.
	 */
	public static function values( array $data, string $key, string $file_path ): array {
		$values = self::mapping( $data, $key, $file_path );
		$empty  = array_keys( $values, null, true );
		if ( array() !== $empty ) {
			throw SourceException::create(
				'invalid_file',
				sprintf(
					/* translators: 1: field name, 2: name inside it. */
					__( 'The "%1$s" field has no value for "%2$s".', 'staticberg' ),
					$key,
					(string) reset( $empty )
				),
				$file_path
			);
		}

		return $values;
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

	/**
	 * Reads a boolean field.
	 *
	 * @param array<string, mixed> $data      Decoded mapping.
	 * @param string               $key       Field name.
	 * @param string               $file_path Source path for diagnostics.
	 * @return bool Field value; false when absent.
	 * @throws SourceException With code `invalid_file` when the field is not a boolean.
	 */
	public static function bool( array $data, string $key, string $file_path ): bool {
		$value = $data[ $key ] ?? false;
		if ( ! is_bool( $value ) ) {
			throw SourceException::create(
				'invalid_file',
				sprintf(
					/* translators: %s: field name. */
					__( 'The "%s" field must be true or false.', 'staticberg' ),
					$key
				),
				$file_path
			);
		}

		return $value;
	}

	/**
	 * Reads a list of objects.
	 *
	 * @param array<string, mixed> $data      Decoded mapping.
	 * @param string               $key       Field name.
	 * @param string               $file_path Source path for diagnostics.
	 * @return array<int, array<string, mixed>> The entries; empty when absent.
	 * @throws SourceException With code `invalid_file` when the field is not a list of objects.
	 */
	public static function entries( array $data, string $key, string $file_path ): array {
		$value = $data[ $key ] ?? array();
		if ( ! is_array( $value ) || ! array_is_list( $value ) || array() !== array_filter( $value, static fn( mixed $entry ): bool => ! is_array( $entry ) || ( array() !== $entry && array_is_list( $entry ) ) ) ) {
			throw SourceException::create(
				'invalid_file',
				sprintf(
					/* translators: %s: field name. */
					__( 'The "%s" field must be a list of objects.', 'staticberg' ),
					$key
				),
				$file_path
			);
		}

		return $value;
	}

	/**
	 * Reads the `slug` that identifies an entry.
	 *
	 * @param array<string, mixed> $entry     Decoded entry.
	 * @param string               $file_path Source path for diagnostics.
	 * @return string Slug.
	 * @throws SourceException With code `invalid_file` when it is missing or contains a slash.
	 */
	public static function slug( array $entry, string $file_path ): string {
		$slug = self::string( $entry, 'slug', $file_path, true );
		if ( str_contains( $slug, '/' ) ) {
			throw SourceException::create( 'invalid_file', __( 'A slug cannot contain a slash.', 'staticberg' ), $file_path );
		}

		return $slug;
	}

	/**
	 * Rejects an entry whose slug is already taken.
	 *
	 * @param array<string, mixed> $entries   Entries found so far, by slug.
	 * @param string               $slug      Slug of the next entry.
	 * @param string               $file_path Source path for diagnostics.
	 * @throws SourceException With code `invalid_file` when the slug repeats.
	 */
	public static function assert_unique( array $entries, string $slug, string $file_path ): void {
		if ( isset( $entries[ $slug ] ) ) {
			throw SourceException::create(
				'invalid_file',
				sprintf(
					/* translators: %s: slug. */
					__( 'The slug "%s" is used twice.', 'staticberg' ),
					$slug
				),
				$file_path
			);
		}
	}

	/**
	 * Tells whether a theme's or plugin's slug is safe as a directory name.
	 *
	 * @param string $name Slug.
	 * @return bool False for a path or a hidden name.
	 */
	public static function is_directory_name( string $name ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,99}$/D', $name ) && ! str_ends_with( $name, '.' );
	}
}
