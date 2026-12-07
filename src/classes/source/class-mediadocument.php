<?php
/**
 * The `.staticberg/media.json` source file.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Parses and serializes alt text, captions, and descriptions, keyed by portable media path.
 *
 * Files under `public/media/` are the attachments; this file only adds their text metadata.
 */
final class MediaDocument {
	/**
	 * Source path of the file.
	 *
	 * @var string
	 */
	public const PATH = '.staticberg/media.json';

	/**
	 * Fields recorded for each file.
	 *
	 * @var string[]
	 */
	private const FIELDS = array( 'alt', 'caption', 'description' );

	/**
	 * Parses and validates the file.
	 *
	 * @param string $json File contents.
	 * @return array<string, array{alt: string, caption: string, description: string}> Metadata by portable media path.
	 * @throws SourceException With code `invalid_file` when the file is malformed or a key is not a media path.
	 */
	public static function parse( string $json ): array {
		$data = SourceJson::decode( $json, self::PATH );
		SourceFields::assert_keys( $data, array( 'media' ), self::PATH );

		$result = array();
		foreach ( SourceFields::mapping( $data, 'media', self::PATH ) as $path => $metadata ) {
			$path = (string) $path;
			if ( ! str_starts_with( $path, MediaReferences::PREFIX ) ) {
				throw SourceException::create( 'invalid_file', __( 'Media keys must be paths under "public/media/".', 'staticberg' ), self::PATH );
			}
			SourcePath::assert_safe( $path );
			if ( ! is_array( $metadata ) ) {
				throw SourceException::create( 'invalid_file', __( 'Media metadata must be an object.', 'staticberg' ), self::PATH );
			}
			SourceFields::assert_keys( $metadata, self::FIELDS, self::PATH );
			$result[ $path ] = array(
				'alt'         => SourceFields::string( $metadata, 'alt', self::PATH ),
				'caption'     => SourceFields::string( $metadata, 'caption', self::PATH ),
				'description' => SourceFields::string( $metadata, 'description', self::PATH ),
			);
		}

		return $result;
	}

	/**
	 * Serializes metadata sorted by path, omitting files and fields without text.
	 *
	 * @param array<string, array{alt: string, caption: string, description: string}> $media Metadata by portable media path.
	 * @return string File contents, or an empty string when no file has metadata and the file should not exist.
	 */
	public static function serialize( array $media ): string {
		ksort( $media, SORT_STRING );
		$entries = array();
		foreach ( $media as $path => $metadata ) {
			$metadata = array_filter( $metadata, static fn( string $value ): bool => '' !== $value );
			if ( array() !== $metadata ) {
				$entries[ $path ] = $metadata;
			}
		}

		return array() === $entries ? '' : SourceJson::encode( array( 'media' => $entries ) );
	}
}
