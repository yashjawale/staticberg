<?php
/**
 * The `.staticberg/global-styles.json` source file.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Parses and serializes the site's global styles overrides in WordPress's native `theme.json` shape.
 *
 * The file holds only what the site owner changed in the Site Editor, never a copy of the theme's own
 * `theme.json`. It has no `formatVersion`: `version` is the `theme.json` schema version, kept as stored.
 * Keys are sorted so a re-export never reorders what was exported before. A `$schema` key, which editors
 * use for completion, is accepted and dropped.
 */
final class GlobalStylesDocument {
	/**
	 * Source path of the file.
	 *
	 * @var string
	 */
	public const PATH = '.staticberg/global-styles.json';

	/**
	 * Marker WordPress stores in its user global styles record.
	 *
	 * @var string
	 */
	private const USER_MARKER = 'isGlobalStylesUserThemeJSON';

	/**
	 * Parses and validates the file.
	 *
	 * @param string $json File contents.
	 * @return \stdClass Global styles with `version` (when present), `settings`, and `styles`, keys sorted.
	 * @throws SourceException With code `invalid_file` when the file is malformed or has an unsupported key.
	 */
	public static function parse( string $json ): \stdClass {
		try {
			$data = json_decode( $json, false, 64, JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Must stay objects so an empty one is not read as a list, and must run without WordPress.
		} catch ( \JsonException $exception ) {
			throw SourceException::create( 'invalid_file', __( 'The file is not valid JSON.', 'staticberg' ), self::PATH, $exception );
		}
		if ( ! $data instanceof \stdClass ) {
			throw SourceException::create( 'invalid_file', __( 'The file must contain a JSON object.', 'staticberg' ), self::PATH );
		}

		SourceFields::assert_keys( get_object_vars( $data ), array( '$schema', 'version', 'settings', 'styles' ), self::PATH );
		unset( $data->{'$schema'} );
		if ( isset( $data->version ) && ! is_int( $data->version ) ) {
			throw SourceException::create( 'invalid_file', __( 'The "version" must be an integer.', 'staticberg' ), self::PATH );
		}
		foreach ( array( 'settings', 'styles' ) as $key ) {
			if ( isset( $data->$key ) && ! $data->$key instanceof \stdClass ) {
				throw SourceException::create(
					'invalid_file',
					sprintf(
						/* translators: %s: field name. */
						__( 'The "%s" field must be an object.', 'staticberg' ),
						$key
					),
					self::PATH
				);
			}
		}

		return self::sort( $data );
	}

	/**
	 * Converts a stored global styles record to its source form.
	 *
	 * @param string $content Content of the `wp_global_styles` record.
	 * @return \stdClass|null The styles without WordPress's marker, or null when the record holds no customization or is not valid JSON.
	 */
	public static function from_record( string $content ): ?\stdClass {
		$data = json_decode( $content, false, 64 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Must stay objects so an empty one is not read as a list, and must run without WordPress.
		if ( ! $data instanceof \stdClass ) {
			return null;
		}
		unset( $data->{self::USER_MARKER} );
		foreach ( array( 'settings', 'styles' ) as $key ) {
			// WordPress saves a part with nothing in it as `[]`, because PHP cannot tell an empty object from an empty list.
			if ( isset( $data->$key ) && array() === $data->$key ) {
				unset( $data->$key );
			}
		}
		if ( ! isset( $data->settings ) && ! isset( $data->styles ) ) {
			return null;
		}

		return self::sort( $data );
	}

	/**
	 * Serializes the styles.
	 *
	 * @param \stdClass $styles Styles from {@see self::from_record()}, possibly with media references converted.
	 * @return string File contents.
	 * @throws SourceException With code `invalid_file` when the data cannot be encoded.
	 */
	public static function serialize( \stdClass $styles ): string {
		return SourceJson::encode_native( self::sort( $styles ) );
	}

	/**
	 * Builds the content of WordPress's user global styles record.
	 *
	 * @param \stdClass $styles   Parsed styles.
	 * @param int       $fallback Schema version to use when the file has none.
	 * @return \stdClass Record data, with the marker WordPress uses to tell it from a theme's own file.
	 */
	public static function to_record( \stdClass $styles, int $fallback ): \stdClass {
		$record                      = new \stdClass();
		$record->version             = $styles->version ?? $fallback;
		$record->{self::USER_MARKER} = true;
		foreach ( array( 'settings', 'styles' ) as $key ) {
			if ( isset( $styles->$key ) ) {
				$record->$key = $styles->$key;
			}
		}

		return $record;
	}

	/**
	 * Lists the font families that load files from another server.
	 *
	 * Only families declared in the styles' settings are listed: those are what WordPress prints `@font-face`
	 * rules for, so they are what the published site downloads. A local file is a `public/design/fonts/`
	 * path by then and a theme file uses `file:`, so any http(s) URL is external.
	 *
	 * @param \stdClass $styles Parsed styles, with font URLs already portable.
	 * @return array<string, string[]> Sorted host names by family name.
	 */
	public static function external_fonts( \stdClass $styles ): array {
		$settings = isset( $styles->settings ) && $styles->settings instanceof \stdClass ? $styles->settings : new \stdClass();
		$scopes   = array( $settings );
		// Fonts can also be declared for a single block type.
		if ( isset( $settings->blocks ) && $settings->blocks instanceof \stdClass ) {
			foreach ( get_object_vars( $settings->blocks ) as $block ) {
				if ( $block instanceof \stdClass ) {
					$scopes[] = $block;
				}
			}
		}

		$hosts = array();
		foreach ( $scopes as $scope ) {
			$origins = $scope->typography->fontFamilies ?? null;
			if ( ! $origins instanceof \stdClass ) {
				continue;
			}
			// Origins such as `custom` and `theme`, each a list of families.
			foreach ( get_object_vars( $origins ) as $families ) {
				foreach ( is_array( $families ) ? $families : array() as $family ) {
					// As an array, because theme.json's camelCase keys are not valid snake_case property names.
					$family = $family instanceof \stdClass ? get_object_vars( $family ) : array();
					if ( ! isset( $family['fontFace'] ) || ! is_array( $family['fontFace'] ) ) {
						continue;
					}
					$name = (string) ( $family['name'] ?? $family['slug'] ?? $family['fontFamily'] ?? '' );
					foreach ( $family['fontFace'] as $face ) {
						foreach ( (array) ( $face->src ?? array() ) as $src ) {
							if ( is_string( $src ) && 1 === preg_match( '#^https?://([^/?\#:]+)#i', $src, $match ) ) {
								$hosts[ $name ][ strtolower( $match[1] ) ] = true;
							}
						}
					}
				}
			}
		}

		ksort( $hosts, SORT_STRING );
		return array_map(
			static function ( array $names ): array {
				$names = array_keys( $names );
				sort( $names, SORT_STRING );
				return $names;
			},
			$hosts
		);
	}

	/**
	 * Sorts object keys at every depth and keeps list order, which is meaningful.
	 *
	 * @param mixed $node Decoded JSON.
	 * @return mixed The same data with object keys sorted.
	 */
	private static function sort( mixed $node ): mixed {
		if ( is_array( $node ) ) {
			return array_map( array( self::class, 'sort' ), $node );
		}
		if ( ! $node instanceof \stdClass ) {
			return $node;
		}

		$properties = get_object_vars( $node );
		ksort( $properties, SORT_STRING );
		$sorted = new \stdClass();
		foreach ( $properties as $key => $value ) {
			// Numeric keys come back from get_object_vars() as integers; property names are strings.
			$sorted->{ (string) $key} = self::sort( $value );
		}

		return $sorted;
	}
}
