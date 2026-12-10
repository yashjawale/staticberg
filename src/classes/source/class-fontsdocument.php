<?php
/**
 * The `.staticberg/fonts.json` source file.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Parses and serializes the fonts installed in the WordPress Font Library.
 *
 * A family is `array{slug: string, name: string, fontFamily: string, preview: string, faces: array<int, array<string, string|int|string[]>>}`.
 * A face keeps the settings WordPress stores for it, named as in `theme.json`: `fontFamily`, `fontStyle`,
 * `fontWeight`, `src`, and the optional properties of {@see self::FACE_KEYS}. Each `src` is either a
 * portable path under `public/design/fonts/` for a file WordPress hosts, or an external URL that stays external.
 *
 * Which of the installed fonts are active is not recorded here: active fonts are listed in
 * `.staticberg/global-styles.json` under `settings.typography.fontFamilies.custom`.
 */
final class FontsDocument {
	/**
	 * Source path of the file.
	 *
	 * @var string
	 */
	public const PATH = '.staticberg/fonts.json';

	/**
	 * Settings a font face may have, which are the properties of WordPress's font face schema.
	 *
	 * @var string[]
	 */
	public const FACE_KEYS = array(
		'fontFamily',
		'fontStyle',
		'fontWeight',
		'fontDisplay',
		'src',
		'fontStretch',
		'ascentOverride',
		'descentOverride',
		'fontVariant',
		'fontFeatureSettings',
		'fontVariationSettings',
		'lineGapOverride',
		'sizeAdjust',
		'unicodeRange',
		'preview',
	);

	/**
	 * Parses and validates the file.
	 *
	 * @param string $json File contents.
	 * @return array<int, array<string, mixed>> Families in file order.
	 * @throws SourceException With code `invalid_file` when an entry is malformed or duplicated, or `invalid_path` when a font path is unsafe.
	 */
	public static function parse( string $json ): array {
		$data = SourceJson::decode( $json, self::PATH );
		SourceFields::assert_keys( $data, array( 'families' ), self::PATH );

		$families = array();
		foreach ( SourceFields::entries( $data, 'families', self::PATH ) as $entry ) {
			SourceFields::assert_keys( $entry, array( 'slug', 'name', 'fontFamily', 'preview', 'faces' ), self::PATH );
			$slug = SourceFields::slug( $entry, self::PATH );
			SourceFields::assert_unique( $families, $slug, self::PATH );

			$faces = array();
			foreach ( SourceFields::entries( $entry, 'faces', self::PATH ) as $face ) {
				$faces[] = self::parse_face( $face, $slug );
			}
			$families[ $slug ] = array(
				'slug'       => $slug,
				'name'       => SourceFields::string( $entry, 'name', self::PATH, true ),
				'fontFamily' => SourceFields::string( $entry, 'fontFamily', self::PATH, true ),
				'preview'    => SourceFields::string( $entry, 'preview', self::PATH ),
				'faces'      => $faces,
			);
		}

		return array_values( $families );
	}

	/**
	 * Serializes families sorted by slug, omitting empty optional fields.
	 *
	 * @param array<int, array<string, mixed>> $families Families in the shape described by the class.
	 * @return string File contents, or an empty string when no font is installed and the file should not exist.
	 */
	public static function serialize( array $families ): string {
		if ( array() === $families ) {
			return '';
		}

		usort( $families, static fn( array $a, array $b ): int => strcmp( $a['slug'], $b['slug'] ) );
		$families = array_map(
			static function ( array $family ): array {
				// A stable order that does not depend on when the faces were installed.
				usort( $family['faces'], static fn( array $a, array $b ): int => strcmp( self::face_order( $a ), self::face_order( $b ) ) );
				$family['faces'] = array_map(
					static function ( array $face ): array {
						ksort( $face, SORT_STRING );
						return $face;
					},
					$family['faces']
				);

				return array_filter( $family, static fn( mixed $value ): bool => array() !== $value && '' !== $value );
			},
			$families
		);

		return SourceJson::encode( array( 'families' => $families ) );
	}

	/**
	 * Validates a font face.
	 *
	 * @param array<string, mixed> $face   Decoded face.
	 * @param string               $family Slug of the family it belongs to, for diagnostics.
	 * @return array<string, mixed> The face with settings kept as given.
	 * @throws SourceException With code `invalid_file` or `invalid_path`.
	 */
	private static function parse_face( array $face, string $family ): array {
		SourceFields::assert_keys( $face, self::FACE_KEYS, self::PATH );
		foreach ( $face as $key => $value ) {
			// WordPress accepts a numeric font weight, so keep that as an integer rather than turning it into text.
			if ( 'src' === $key ? ! self::is_src( $value ) : ! ( is_string( $value ) || ( 'fontWeight' === $key && is_int( $value ) ) ) ) {
				throw SourceException::create(
					'invalid_file',
					sprintf(
						/* translators: 1: font face setting, 2: font family slug. */
						__( 'The "%1$s" of a face of the font "%2$s" has an unsupported value.', 'staticberg' ),
						$key,
						$family
					),
					self::PATH
				);
			}
		}
		foreach ( array( 'fontFamily', 'src' ) as $required ) {
			if ( empty( $face[ $required ] ) ) {
				throw SourceException::create(
					'invalid_file',
					sprintf(
						/* translators: 1: font face setting, 2: font family slug. */
						__( 'A face of the font "%2$s" has no "%1$s".', 'staticberg' ),
						$required,
						$family
					),
					self::PATH
				);
			}
		}
		foreach ( (array) $face['src'] as $src ) {
			self::assert_src( $src );
		}

		return $face;
	}

	/**
	 * Tells whether a value has the shape of a `src`: one string or a list of strings.
	 *
	 * @param mixed $value Decoded value.
	 * @return bool Whether it is a string, or a non-empty list of strings.
	 */
	private static function is_src( mixed $value ): bool {
		return is_string( $value ) || ( is_array( $value ) && array() !== $value && array_is_list( $value ) && array_filter( $value, 'is_string' ) === $value );
	}

	/**
	 * Checks that a `src` is a file source holds or an external URL.
	 *
	 * @param string $src One `src` value.
	 * @throws SourceException With code `invalid_file` for any other value, or `invalid_path` for an unsafe path, naming this file.
	 */
	private static function assert_src( string $src ): void {
		if ( 1 === preg_match( '#^https?://#i', $src ) ) {
			return;
		}
		if ( ! str_starts_with( $src, FontReferences::PREFIX ) ) {
			throw SourceException::create( 'invalid_file', __( 'A font "src" must be an http(s) URL or a file under public/design/fonts/.', 'staticberg' ), self::PATH );
		}
		try {
			SourcePath::assert_safe( $src );
		} catch ( SourceException $exception ) {
			// Name the fonts file, which holds the bad value, instead of the value itself.
			throw SourceException::create(
				'invalid_path',
				sprintf(
					/* translators: %s: font path. */
					__( 'The font path "%s" is not a safe, portable path.', 'staticberg' ),
					$src
				),
				self::PATH,
				$exception
			);
		}
	}

	/**
	 * Builds the key faces are ordered by.
	 *
	 * @param array<string, mixed> $face A face.
	 * @return string Style, weight, stretch, and finally the sources, so equal faces never swap places.
	 */
	private static function face_order( array $face ): string {
		return implode( "\0", array( (string) ( $face['fontStyle'] ?? '' ), sprintf( '%08s', $face['fontWeight'] ?? '' ), (string) ( $face['fontStretch'] ?? '' ), implode( ',', (array) $face['src'] ) ) );
	}
}
