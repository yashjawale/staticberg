<?php
/**
 * Versioned JSON files in the portable source's `.staticberg/` directory.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Reads and writes the shared JSON files, which all carry a format version.
 */
final class SourceJson {
	/**
	 * The only source format version this plugin reads and writes.
	 *
	 * @var int
	 */
	public const FORMAT_VERSION = 1;

	/**
	 * Decodes a source JSON file and checks its format version.
	 *
	 * @param string $json      File contents.
	 * @param string $file_path Source path for diagnostics.
	 * @return array<string, mixed> The file's data without `formatVersion`.
	 * @throws SourceException With code `invalid_file` when the JSON is malformed or has an unsupported version.
	 */
	public static function decode( string $json, string $file_path ): array {
		try {
			$data = json_decode( $json, true, 64, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $exception ) {
			throw SourceException::create( 'invalid_file', __( 'The file is not valid JSON.', 'staticberg' ), $file_path, $exception );
		}
		if ( ! is_array( $data ) || array_is_list( $data ) ) {
			throw SourceException::create( 'invalid_file', __( 'The file must contain a JSON object.', 'staticberg' ), $file_path );
		}
		if ( self::FORMAT_VERSION !== ( $data['formatVersion'] ?? null ) ) {
			throw SourceException::create(
				'invalid_file',
				sprintf(
					/* translators: %d: supported format version. */
					__( 'The "formatVersion" must be %d, the only version this plugin understands.', 'staticberg' ),
					self::FORMAT_VERSION
				),
				$file_path
			);
		}
		unset( $data['formatVersion'] );

		return $data;
	}

	/**
	 * Encodes data as a deterministic, diff-friendly source JSON file.
	 *
	 * @param array<string, mixed> $data File data without `formatVersion`; use `(object) array()` for an empty JSON object.
	 * @return string File contents ending in a newline.
	 * @throws SourceException With code `invalid_file` when the data cannot be encoded.
	 */
	public static function encode( array $data ): string {
		try {
			// Plain json_encode keeps this class usable (and testable) without WordPress; the flags keep paths and text readable.
			return json_encode( array( 'formatVersion' => self::FORMAT_VERSION ) + $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n"; // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Source files need exact, deterministic flags and must be encodable without loading WordPress.
		} catch ( \JsonException $exception ) {
			throw SourceException::create( 'invalid_file', __( 'The data could not be encoded as JSON.', 'staticberg' ), '', $exception );
		}
	}

	/**
	 * Encodes data in a native WordPress JSON shape, which has no `formatVersion` of its own.
	 *
	 * @param mixed $data Decoded data, with objects as `stdClass` so an empty object stays one.
	 * @return string File contents ending in a newline.
	 * @throws SourceException With code `invalid_file` when the data cannot be encoded.
	 */
	public static function encode_native( mixed $data ): string {
		try {
			return json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n"; // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Source files need exact, deterministic flags and must be encodable without loading WordPress.
		} catch ( \JsonException $exception ) {
			throw SourceException::create( 'invalid_file', __( 'The data could not be encoded as JSON.', 'staticberg' ), '', $exception );
		}
	}
}
