<?php
/**
 * Names the custom fields that source carries, and converts their values.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * A field is carried when a plugin, theme, or WordPress registers it for its post type with `show_in_rest`, as
 * `footnotes` is. Registration says the field is content the public may read, which hidden bookkeeping is not.
 */
final class CustomFields {
	/**
	 * Fields that the document format already holds in its own way.
	 *
	 * @var string[]
	 */
	private const OWN_FIELDS = array( '_thumbnail_id', '_wp_page_template' );

	/**
	 * Lists the fields carried for a post type.
	 *
	 * @param string $post_type Post type name.
	 * @return array<string, array{type: string, single: bool, numbers: bool}> By field name; `numbers` is true for a field of whole numbers, which may be database IDs.
	 */
	public static function registered( string $post_type ): array {
		$fields = array();
		// Fields registered for every post type, then those of this one.
		foreach ( array_merge( get_registered_meta_keys( 'post' ), get_registered_meta_keys( 'post', $post_type ) ) as $key => $arguments ) {
			$rest = $arguments['show_in_rest'];
			// A schema can keep a field out of what visitors read; such a value must not reach a public repository.
			if ( ! $rest || in_array( (string) $key, self::OWN_FIELDS, true ) || ( isset( $rest['schema']['context'] ) && ! in_array( 'view', $rest['schema']['context'], true ) ) ) {
				continue;
			}
			$type           = (string) $arguments['type'];
			$fields[ $key ] = array(
				'type'    => $type,
				'single'  => (bool) $arguments['single'],
				'numbers' => 'integer' === $type || ( 'array' === $type && 'integer' === ( $rest['schema']['items']['type'] ?? '' ) ),
			);
		}

		return $fields;
	}

	/**
	 * Reads the carried fields of one post, as source writes them.
	 *
	 * A value that does not match its registered type is left out, as import would refuse it.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $post_type Its post type.
	 * @return array<string, mixed> Values by field name, in name order; a field with several values holds a list.
	 */
	public static function read( int $post_id, string $post_type ): array {
		$values = array();
		foreach ( self::registered( $post_type ) as $key => $field ) {
			if ( ! metadata_exists( 'post', $post_id, $key ) ) {
				continue;
			}
			$stored = array_map( static fn( mixed $value ): mixed => self::typed( $value, $field['type'] ), get_post_meta( $post_id, $key, false ) );
			$stored = $field['single'] ? array_slice( $stored, 0, 1 ) : $stored;
			if ( array() === array_filter( $stored, static fn( mixed $value ): bool => ! self::accepts( $field['type'], $value ) ) ) {
				$values[ $key ] = $field['single'] ? $stored[0] : $stored;
			}
		}
		ksort( $values, SORT_STRING );

		return $values;
	}

	/**
	 * Requires every field the source uses to be registered on this site, with a matching value, before it changes.
	 *
	 * @param Source $source Validated source.
	 * @throws SourceException With code `missing_field` when a field is not registered, or `invalid_file` when a value has the wrong type.
	 */
	public function assert_registered( Source $source ): void {
		foreach ( $source->documents as $document ) {
			$fields = self::registered( $document->type );
			foreach ( $document->meta as $key => $value ) {
				$field = $fields[ $key ] ?? null;
				if ( null === $field ) {
					/* translators: 1: custom field name, 2: post type name. */
					throw SourceException::create( 'missing_field', sprintf( __( 'The custom field "%1$s" is not registered for "%2$s" items on this site. Activate the plugin or theme that registers it, then import again.', 'staticberg' ), $key, $document->type ), $document->file_path() );
				}
				$items = $field['single'] ? array( $value ) : $value;
				if ( ! is_array( $items ) || ! array_is_list( $items ) || array() !== array_filter( $items, static fn( mixed $item ): bool => ! self::accepts( $field['type'], $item ) ) ) {
					/* translators: %s: custom field name. */
					throw SourceException::create( 'invalid_file', sprintf( __( 'The value of the custom field "%s" does not match its registered type.', 'staticberg' ), $key ), $document->file_path() );
				}
			}
		}
	}

	/**
	 * Says whether a value fits a registered field type.
	 *
	 * WordPress stores every scalar as text, so text is accepted wherever it may have been stored.
	 *
	 * @param string $type  Registered type.
	 * @param mixed  $value One value.
	 * @return bool True when it fits.
	 */
	public static function accepts( string $type, mixed $value ): bool {
		return match ( $type ) {
			'string'  => is_string( $value ),
			'integer' => is_int( $value ) || is_string( $value ),
			'number'  => is_int( $value ) || is_float( $value ) || is_string( $value ),
			'boolean' => is_bool( $value ) || is_string( $value ),
			default   => is_string( $value ) || ( is_array( $value ) && self::is_plain( $value ) ),
		};
	}

	/**
	 * Says whether a list or group holds no PHP object, which YAML would silently write as nothing.
	 *
	 * @param array<mixed> $value List or group.
	 * @return bool True when it holds only scalars, nulls, and further plain arrays.
	 */
	private static function is_plain( array $value ): bool {
		foreach ( $value as $item ) {
			if ( is_object( $item ) || ( is_array( $item ) && ! self::is_plain( $item ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Writes a stored value as its registered type, when saving it again would store the same text.
	 *
	 * @param mixed  $value Stored value.
	 * @param string $type  Registered type.
	 * @return mixed A number or boolean for such a field, otherwise the value unchanged.
	 */
	public static function typed( mixed $value, string $type ): mixed {
		if ( ! is_string( $value ) ) {
			return $value;
		}

		return match ( true ) {
			'integer' === $type && (string) (int) $value === $value => (int) $value,
			'number' === $type && is_numeric( $value ) && (string) (float) $value === $value => (float) $value,
			'boolean' === $type && '1' === $value => true,
			'boolean' === $type && '' === $value => false,
			default => $value,
		};
	}

	/**
	 * Changes every piece of text in a value, including text inside lists, groups, and JSON stored as text.
	 *
	 * WordPress keeps footnotes as JSON text, whose escaped slashes would hide the links in it. JSON is encoded
	 * again only when something in it changed, without escaping slashes, so that the next conversion sees them.
	 *
	 * @param mixed    $value  Field value.
	 * @param \Closure $change `fn( string $text ): string`.
	 * @return mixed The value with its text changed.
	 */
	public static function map_text( mixed $value, \Closure $change ): mixed {
		if ( is_array( $value ) ) {
			return array_map( static fn( mixed $item ): mixed => self::map_text( $item, $change ), $value );
		}
		if ( $value instanceof \stdClass ) {
			return (object) self::map_text( (array) $value, $change );
		}
		if ( ! is_string( $value ) ) {
			return $value;
		}

		// Objects stay objects when decoded, so that an empty one is not written back as a list.
		$decoded = str_starts_with( $value, '[' ) || str_starts_with( $value, '{' ) ? json_decode( $value ) : null;
		if ( is_array( $decoded ) || $decoded instanceof \stdClass ) {
			$changed = self::map_text( $decoded, $change );

			// Loose comparison, because converted objects are new instances.
			// phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Objects need value equality, and this pure method runs without WordPress in unit tests.
			return $changed == $decoded ? $value : (string) json_encode( $changed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		}

		return $change( $value );
	}
}
