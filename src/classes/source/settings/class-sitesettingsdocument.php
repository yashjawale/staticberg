<?php
/**
 * The `.staticberg/site.json` source file.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

use Staticberg\Build\UrlParser;

/**
 * Parses and serializes the allowlisted site settings.
 *
 * The normalized settings array uses only these keys, and any may be absent when parsed from a
 * hand-written file (import then leaves WordPress's own default):
 *
 * - `title`, `tagline`: strings as WordPress stores them.
 * - `language`: BCP 47-style locale such as `en-US`.
 * - `timezone`: a named zone such as `Europe/Paris`, `UTC`, or a UTC offset such as `+05:30`.
 * - `postsPerPage`: integer of at least 1.
 * - `permalinks`: `structure` (empty for plain permalinks), `categoryBase`, `tagBase`.
 * - `homepage`: `show` (`posts` or `page`), and for `page`, optional `page` and `postsPage` page paths.
 * - `logo`, `icon`: portable media paths (`public/media/...`) of the site logo and the site icon.
 *
 * The file also holds the theme declaration (`theme`), the plugin declarations (`plugins`, left out when there are none), the Markdown documentation sections (`docs`), whether the
 * site has search (`search`, written only when true), and the
 * `destination`: the public address the site is published at, which a build needs and a fork's pull request cannot
 * get from a repository setting. Each has its own parser, because import and build read them at different times.
 */
final class SiteSettingsDocument {
	/**
	 * Source path of the file.
	 *
	 * @var string
	 */
	public const PATH = '.staticberg/site.json';

	/**
	 * Parses and validates the file.
	 *
	 * @param string $json File contents.
	 * @return array<string, mixed> Normalized settings.
	 * @throws SourceException With code `invalid_file` when the file is malformed or invalid.
	 */
	public static function parse( string $json ): array {
		$data = SourceJson::decode( $json, self::PATH );
		SourceFields::assert_keys( $data, array( 'site', 'theme', 'plugins', 'destination', 'docs', 'search' ), self::PATH );
		$site = SourceFields::mapping( $data, 'site', self::PATH );
		SourceFields::assert_keys( $site, array( 'title', 'tagline', 'language', 'timezone', 'postsPerPage', 'permalinks', 'homepage', 'logo', 'icon' ), self::PATH );

		$settings = array();
		foreach ( array( 'title', 'tagline' ) as $key ) {
			if ( isset( $site[ $key ] ) ) {
				$settings[ $key ] = SourceFields::string( $site, $key, self::PATH );
			}
		}
		if ( isset( $site['language'] ) ) {
			$settings['language'] = SourceFields::string( $site, 'language', self::PATH );
			// A locale is a language with optional region, script, or variant parts.
			if ( ! preg_match( '/^[A-Za-z]{2,3}(?:[-@][A-Za-z0-9]+)*$/', $settings['language'] ) ) {
				throw SourceException::create( 'invalid_file', __( 'The "language" must be a locale such as "en-US".', 'staticberg' ), self::PATH );
			}
		}
		if ( isset( $site['timezone'] ) ) {
			$settings['timezone'] = SourceFields::string( $site, 'timezone', self::PATH );
			// WordPress stores either a named zone or a fixed offset, so those are the two shapes accepted.
			if ( ! in_array( $settings['timezone'], timezone_identifiers_list( \DateTimeZone::ALL_WITH_BC ), true ) && ! preg_match( '/^[+-](?:0\d|1[0-4]):[0-5]\d$/', $settings['timezone'] ) ) {
				throw SourceException::create( 'invalid_file', __( 'The "timezone" must be a named zone such as "Europe/Paris" or a UTC offset such as "+05:30".', 'staticberg' ), self::PATH );
			}
		}
		if ( isset( $site['postsPerPage'] ) ) {
			$settings['postsPerPage'] = SourceFields::int( $site, 'postsPerPage', self::PATH, 10 );
			if ( $settings['postsPerPage'] < 1 ) {
				throw SourceException::create( 'invalid_file', __( 'The "postsPerPage" must be at least 1.', 'staticberg' ), self::PATH );
			}
		}
		if ( isset( $site['permalinks'] ) ) {
			$settings['permalinks'] = self::parse_permalinks( SourceFields::mapping( $site, 'permalinks', self::PATH ) );
		}
		if ( isset( $site['homepage'] ) ) {
			$settings['homepage'] = self::parse_homepage( SourceFields::mapping( $site, 'homepage', self::PATH ) );
		}
		foreach ( array( 'logo', 'icon' ) as $key ) {
			if ( isset( $site[ $key ] ) ) {
				$settings[ $key ] = SourceFields::string( $site, $key, self::PATH, true );
				if ( ! str_starts_with( $settings[ $key ], MediaReferences::PREFIX ) ) {
					throw SourceException::create(
						'invalid_file',
						sprintf(
							/* translators: 1: field name, 2: required path prefix. */
							__( 'The "%1$s" must be a path under "%2$s".', 'staticberg' ),
							$key,
							MediaReferences::PREFIX
						),
						self::PATH
					);
				}
				SourcePath::assert_safe( $settings[ $key ] );
			}
		}

		return $settings;
	}

	/**
	 * Parses the file's theme declaration.
	 *
	 * @param string $json File contents.
	 * @return ThemeDeclaration Declared theme.
	 * @throws SourceException With code `theme_required` when no theme is declared, or `invalid_file` when the file or the declaration is invalid.
	 */
	public static function parse_theme( string $json ): ThemeDeclaration {
		$data = SourceJson::decode( $json, self::PATH );
		if ( ! array_key_exists( 'theme', $data ) ) {
			throw SourceException::create( 'theme_required', __( 'The source must declare its theme under "theme".', 'staticberg' ), self::PATH );
		}

		return ThemeDeclaration::from_array( SourceFields::mapping( $data, 'theme', self::PATH ) );
	}

	/**
	 * Parses the file's plugin declarations.
	 *
	 * @param string $json File contents.
	 * @return list<PluginDeclaration> Declared plugins in slug order; empty when the file has none.
	 * @throws SourceException With code `invalid_file` when the file or a declaration is invalid.
	 */
	public static function parse_plugins( string $json ): array {
		return PluginDeclaration::list_from_array( SourceFields::entries( SourceJson::decode( $json, self::PATH ), 'plugins', self::PATH ) );
	}

	/**
	 * Parses the file's publishing address.
	 *
	 * @param string $json File contents.
	 * @return string The address, or an empty string when the file does not give one.
	 * @throws SourceException With code `invalid_file` when the file is malformed or the address cannot be a site's public URL.
	 */
	public static function parse_destination( string $json ): string {
		$data = SourceJson::decode( $json, self::PATH );
		if ( ! array_key_exists( 'destination', $data ) ) {
			return '';
		}
		$destination = SourceFields::string( $data, 'destination', self::PATH, true );
		// The same rule the dashboard's address field and a build apply, so a source never holds one they would refuse.
		if ( ! UrlParser::is_destination( $destination ) ) {
			throw SourceException::create( 'invalid_file', __( 'The "destination" must be an http or https address without spaces, a user name, a password, "?", or "#", such as "https://owner.github.io/project/".', 'staticberg' ), self::PATH );
		}

		return $destination;
	}

	/**
	 * Tells whether the file turns search on.
	 *
	 * @param string $json File contents.
	 * @return bool False when the file does not say.
	 * @throws SourceException With code `invalid_file` when the file is malformed or the value is not true or false.
	 */
	public static function parse_search( string $json ): bool {
		$data   = SourceJson::decode( $json, self::PATH );
		$search = array_key_exists( 'search', $data ) ? $data['search'] : false;
		if ( ! is_bool( $search ) ) {
			throw SourceException::create( 'invalid_file', __( 'The "search" must be true or false.', 'staticberg' ), self::PATH );
		}

		return $search;
	}

	/**
	 * Parses the file's Markdown documentation sections.
	 *
	 * @param string $json File contents.
	 * @return list<array{title: string, directory: string}> Sections in navigation order; empty when the file has none.
	 * @throws SourceException With code `invalid_file` when the file or the sections are invalid.
	 */
	public static function parse_docs( string $json ): array {
		return DocsSections::parse( SourceFields::mapping( SourceJson::decode( $json, self::PATH ), 'docs', self::PATH ), self::PATH );
	}

	/**
	 * Serializes settings as the file's contents.
	 *
	 * @param array<string, mixed>                          $settings Normalized settings, with keys already in their output order.
	 * @param ThemeDeclaration                              $theme    Theme declaration.
	 * @param list<array{title: string, directory: string}> $sections Markdown documentation sections.
	 * @param string                                        $destination Public address the site is published at; empty to leave it out.
	 * @param bool                                          $search   Whether the site has search; left out when false.
	 * @param PluginDeclaration[]                           $plugins  Plugin declarations; left out when empty.
	 * @return string File contents.
	 */
	public static function serialize( array $settings, ThemeDeclaration $theme, array $sections = array(), string $destination = '', bool $search = false, array $plugins = array() ): string {
		$data = array(
			'site'  => $settings,
			'theme' => $theme->to_array(),
		);
		if ( array() !== $plugins ) {
			$data['plugins'] = array_map( static fn( PluginDeclaration $plugin ): array => $plugin->to_array(), $plugins );
		}
		if ( '' !== $destination ) {
			$data['destination'] = $destination;
		}
		if ( $search ) {
			$data['search'] = true;
		}
		if ( array() !== $sections ) {
			$data['docs'] = array( 'sections' => $sections );
		}

		return SourceJson::encode( $data );
	}

	/**
	 * Validates the permalink settings.
	 *
	 * @param array<string, mixed> $permalinks The `permalinks` mapping.
	 * @return array<string, string> Validated mapping.
	 * @throws SourceException With code `invalid_file` when a value is invalid.
	 */
	private static function parse_permalinks( array $permalinks ): array {
		SourceFields::assert_keys( $permalinks, array( 'structure', 'categoryBase', 'tagBase' ), self::PATH );
		$result = array();
		foreach ( array( 'structure', 'categoryBase', 'tagBase' ) as $key ) {
			if ( isset( $permalinks[ $key ] ) ) {
				$result[ $key ] = SourceFields::string( $permalinks, $key, self::PATH );
			}
		}
		if ( isset( $result['structure'] ) && '' !== $result['structure'] && ! str_starts_with( $result['structure'], '/' ) ) {
			throw SourceException::create( 'invalid_file', __( 'The permalink "structure" must be empty or start with "/".', 'staticberg' ), self::PATH );
		}

		return $result;
	}

	/**
	 * Validates the homepage settings.
	 *
	 * @param array<string, mixed> $homepage The `homepage` mapping.
	 * @return array<string, string> Validated mapping.
	 * @throws SourceException With code `invalid_file` when a value is invalid.
	 */
	private static function parse_homepage( array $homepage ): array {
		SourceFields::assert_keys( $homepage, array( 'show', 'page', 'postsPage' ), self::PATH );
		$show = SourceFields::string( $homepage, 'show', self::PATH, true );
		if ( ! in_array( $show, array( 'posts', 'page' ), true ) ) {
			throw SourceException::create( 'invalid_file', __( 'The homepage "show" must be "posts" or "page".', 'staticberg' ), self::PATH );
		}

		$result = array( 'show' => $show );
		foreach ( array( 'page', 'postsPage' ) as $key ) {
			if ( isset( $homepage[ $key ] ) ) {
				if ( 'page' !== $show ) {
					throw SourceException::create( 'invalid_file', __( 'The homepage "page" and "postsPage" apply only when "show" is "page".', 'staticberg' ), self::PATH );
				}
				$result[ $key ] = SourceFields::string( $homepage, $key, self::PATH, true );
			}
		}

		return $result;
	}
}
