<?php
/**
 * Reads and writes metadata stored beside portable media files.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

/**
 * Defines the sidecar contract for one public media asset.
 */
final class PortableMediaSidecar {
	/** File suffix reserved for portable media metadata. */
	public const SUFFIX = '.staticberg.json';

	/** Maximum supported sidecar size; media metadata should remain small. */
	private const MAX_BYTES = 1048576;

	/**
	 * Parses one media sidecar and attaches its path, derived from the sidecar filename.
	 *
	 * @param string $json Sidecar JSON bytes.
	 * @param string $path Public-relative media path inferred from the sidecar filename.
	 * @return array<string, string> Normalized media record.
	 * @throws \InvalidArgumentException When the sidecar is malformed or unsupported.
	 */
	public function parse( string $json, string $path ): array {
		if ( strlen( $json ) > self::MAX_BYTES ) {
			throw new \InvalidArgumentException( 'Portable media sidecar exceeds the 1 MiB metadata limit.' );
		}
		try {
			$metadata = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $exception ) {
			throw new \InvalidArgumentException( 'Portable media sidecar is not valid JSON.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve JSON details internally; source diagnostics display the safe wrapper.
		}
		if ( ! is_array( $metadata ) || array_is_list( $metadata ) ) {
			throw new \InvalidArgumentException( 'Portable media sidecar must contain a JSON object.' );
		}
		$allowed = array( 'formatVersion', 'id', 'altText', 'caption', 'description' );
		$unknown = array_diff( array_keys( $metadata ), $allowed );
		if ( array() !== $unknown ) {
			throw new \InvalidArgumentException( 'Portable media sidecar contains an unsupported key.' );
		}
		if ( 1 !== ( $metadata['formatVersion'] ?? null ) ) {
			throw new \InvalidArgumentException( 'Portable media sidecar must declare formatVersion 1.' );
		}
		$id = $metadata['id'] ?? null;
		if ( ! is_string( $id ) || ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $id ) ) {
			throw new \InvalidArgumentException( 'Portable media sidecar id must be a UUID version 4 value.' );
		}
		$record = array(
			'id'   => $id,
			'path' => $path,
		);
		foreach ( array( 'altText', 'caption', 'description' ) as $field ) {
			if ( isset( $metadata[ $field ] ) ) {
				if ( ! is_string( $metadata[ $field ] ) ) {
					throw new \InvalidArgumentException( 'Portable media sidecar metadata fields must be strings.' );
				}
				$record[ $field ] = $metadata[ $field ];
			}
		}
		return $record;
	}

	/**
	 * Serializes normalized media metadata without repeating its path.
	 *
	 * @param array<string, mixed> $record Portable media record.
	 * @return string Deterministic JSON document.
	 * @throws \InvalidArgumentException When the record cannot be encoded.
	 */
	public function serialize( array $record ): string {
		$metadata = array(
			'formatVersion' => 1,
			'id'            => $record['id'],
		);
		foreach ( array( 'altText', 'caption', 'description' ) as $field ) {
			if ( isset( $record[ $field ] ) ) {
				$metadata[ $field ] = $record[ $field ];
			}
		}
		try {
			$json = json_encode( $metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n"; // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Keep portable sidecar encoding available in standalone format tests.
		} catch ( \JsonException $exception ) {
			throw new \InvalidArgumentException( 'Portable media metadata could not be encoded.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve encoder detail internally; diagnostics display the safe wrapper.
		}
		if ( strlen( $json ) > self::MAX_BYTES ) {
			throw new \InvalidArgumentException( 'Portable media sidecar exceeds the 1 MiB metadata limit.' );
		}
		return $json;
	}
}
