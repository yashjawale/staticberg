<?php
/**
 * Validates the versioned metadata at the root of a portable source tree.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

use Staticberg\Url\UrlParser;

/**
 * Applies the initial, deliberately small Staticberg source contract.
 */
final class PortableSourceValidator {
	/**
	 * Validates a portable source directory and returns its normalized site configuration.
	 *
	 * @param string $source_directory Directory containing `.staticberg/site.json`.
	 * @return array<string, mixed> Validated site configuration.
	 * @throws \InvalidArgumentException When configuration or source paths are invalid.
	 */
	public function validate_directory( string $source_directory ): array {
		$source_root = realpath( $source_directory );
		if ( false === $source_root || ! is_dir( $source_root ) ) {
			throw new \InvalidArgumentException( 'The portable source directory does not exist.' );
		}

		$metadata_directory = $source_root . DIRECTORY_SEPARATOR . '.staticberg';
		$config_path        = $metadata_directory . DIRECTORY_SEPARATOR . 'site.json';
		if (
			is_link( $metadata_directory ) ||
			! is_dir( $metadata_directory ) ||
			is_link( $config_path ) ||
			! is_file( $config_path ) ||
			! is_readable( $config_path )
		) {
			throw new \InvalidArgumentException(
				'The source must contain a readable .staticberg/site.json file without symlinks.'
			);
		}

		$config_json = file_get_contents( $config_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the local source manifest; no remote URL is requested.
		if ( false === $config_json ) {
			throw new \InvalidArgumentException( 'The portable site configuration could not be read.' );
		}
		try {
			$configuration = json_decode( $config_json, true, 512, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $exception ) {
			throw new \InvalidArgumentException( 'The portable site configuration is not valid JSON.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the parser cause internally; source diagnostics escape messages at presentation boundaries.
		}
		if ( ! is_array( $configuration ) ) {
			throw new \InvalidArgumentException( 'The portable site configuration must be a JSON object.' );
		}

		$this->validate_site_configuration( $configuration );
		if ( isset( $configuration['theme']['path'] ) ) {
			$this->validate_local_theme( $source_root, $configuration['theme']['path'] );
		}

		return $configuration;
	}

	/**
	 * Validates the core site configuration before import or export writes.
	 *
	 * @param array<string, mixed> $configuration Decoded `.staticberg/site.json` data.
	 * @throws \InvalidArgumentException When the configuration is invalid or uses unsupported keys.
	 */
	public function validate_site_configuration( array $configuration ): void {
		$this->assert_keys( $configuration, array( 'formatVersion', 'site', 'theme' ), 'site.json' );

		if ( 1 !== ( $configuration['formatVersion'] ?? null ) ) {
			throw new \InvalidArgumentException( 'site.json must declare formatVersion 1.' );
		}

		$site = $configuration['site'] ?? null;
		if ( ! is_array( $site ) ) {
			throw new \InvalidArgumentException( 'site.json must contain a site object.' );
		}
		$this->assert_keys( $site, array( 'id', 'title', 'language', 'timezone', 'tagline', 'logoMediaId', 'iconMediaId', 'settings' ), 'site' );
		foreach ( array( 'id', 'title', 'language', 'timezone' ) as $required ) {
			if ( ! isset( $site[ $required ] ) || ! is_string( $site[ $required ] ) || '' === trim( $site[ $required ] ) ) {
				throw new \InvalidArgumentException( sprintf( 'site.%s must be a non-empty string.', $required ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The field name comes from a fixed allowlist; the diagnostic adapter escapes displayed messages.
			}
		}
		// Site identity is required to be a canonical UUID version 4.
		if ( ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $site['id'] ) ) {
			throw new \InvalidArgumentException( 'site.id must be a stable UUID version 4 value.' );
		}
		try {
			new \DateTimeZone( $site['timezone'] );
		} catch ( \Exception $exception ) {
			throw new \InvalidArgumentException( 'site.timezone must be a recognized IANA timezone.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve timezone parsing detail internally; source diagnostics use the safe wrapper message.
		}
		if ( isset( $site['tagline'] ) && ! is_string( $site['tagline'] ) ) {
			throw new \InvalidArgumentException( 'site.tagline must be a string when provided.' );
		}
		foreach ( array( 'logoMediaId', 'iconMediaId' ) as $field ) {
			// Optional logo and icon references follow the portable UUID v4 format.
			if ( isset( $site[ $field ] ) && ( ! is_string( $site[ $field ] ) || ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $site[ $field ] ) ) ) {
				throw new \InvalidArgumentException( sprintf( 'site.%s must be a portable UUID v4.', $field ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Field name comes from the fixed schema allowlist.
			}
		}
		if ( isset( $site['settings'] ) ) {
			$this->validate_site_settings( $site['settings'] );
		}

		$theme = $configuration['theme'] ?? null;
		if ( ! is_array( $theme ) ) {
			throw new \InvalidArgumentException( 'site.json must contain a theme object.' );
		}
		$this->assert_keys( $theme, array( 'repository', 'subdirectory', 'ref', 'slug', 'path' ), 'theme' );
		if ( isset( $theme['slug'] ) ) {
			$this->assert_keys( $theme, array( 'slug' ), 'theme' );
			// Theme slugs must be safe WordPress directory names.
			if ( ! is_string( $theme['slug'] ) || ! preg_match( '/^[a-z0-9][a-z0-9-]*$/', $theme['slug'] ) ) {
				throw new \InvalidArgumentException( 'theme.slug must be a valid WordPress.org theme directory slug.' );
			}
		} elseif ( isset( $theme['path'] ) ) {
			$this->assert_keys( $theme, array( 'path' ), 'theme' );
			$this->validate_theme_path( $theme['path'] );
		} else {
			foreach ( array( 'repository', 'ref' ) as $required ) {
				if ( ! isset( $theme[ $required ] ) || ! is_string( $theme[ $required ] ) || '' === trim( $theme[ $required ] ) ) {
					throw new \InvalidArgumentException( sprintf( 'theme.%s must be a non-empty string.', $required ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The field name comes from a fixed allowlist; the diagnostic adapter escapes displayed messages.
				}
			}
			$repository_scheme = UrlParser::parse( $theme['repository'], PHP_URL_SCHEME );
			if (
				false === filter_var( $theme['repository'], FILTER_VALIDATE_URL ) ||
				! in_array( $repository_scheme, array( 'https', 'http' ), true )
			) {
				throw new \InvalidArgumentException( 'theme.repository must be an HTTP or HTTPS URL.' );
			}
			if ( 'github.com' !== strtolower( (string) UrlParser::parse( $theme['repository'], PHP_URL_HOST ) ) || 'https' !== strtolower( (string) $repository_scheme ) ) {
				throw new \InvalidArgumentException( 'Git theme repositories must use HTTPS on github.com.' );
			}
			// Ban dot segments, backslashes, and drive/stream separators in repository subpaths.
			if (
				isset( $theme['subdirectory'] ) &&
				( ! is_string( $theme['subdirectory'] ) || '' === trim( $theme['subdirectory'] ) || str_starts_with( $theme['subdirectory'], '/' ) || preg_match( '#(?:^|/)\.\.?(/|$)|[\\\\:]#', $theme['subdirectory'] ) )
			) {
				throw new \InvalidArgumentException( 'theme.subdirectory must be a non-empty string when provided.' );
			}
		}
	}

	/**
	 * Validates the explicit, portable subset of core WordPress site settings.
	 *
	 * @param mixed $settings Candidate settings map.
	 * @throws \InvalidArgumentException When a setting is unsupported or malformed.
	 */
	private function validate_site_settings( mixed $settings ): void {
		if ( ! is_array( $settings ) || array_is_list( $settings ) ) {
			throw new \InvalidArgumentException( 'site.settings must be an object.' );
		}
		$this->assert_keys( $settings, array( 'permalinkStructure', 'showOnFront', 'frontPageId', 'postsPageId', 'postsPerPage' ), 'site.settings' );
		if ( isset( $settings['permalinkStructure'] ) && ! is_string( $settings['permalinkStructure'] ) ) {
			throw new \InvalidArgumentException( 'site.settings.permalinkStructure must be a string.' );
		}
		if ( isset( $settings['showOnFront'] ) && ! in_array( $settings['showOnFront'], array( 'posts', 'page' ), true ) ) {
			throw new \InvalidArgumentException( 'site.settings.showOnFront must be "posts" or "page".' );
		}
		foreach ( array( 'frontPageId', 'postsPageId' ) as $field ) {
			// Front-page and posts-page references are portable UUID v4 values.
			if ( isset( $settings[ $field ] ) && ( ! is_string( $settings[ $field ] ) || ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $settings[ $field ] ) ) ) {
				throw new \InvalidArgumentException( sprintf( 'site.settings.%s must be a portable UUID v4.', $field ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Field name is from a fixed setting allowlist.
			}
		}
		if ( isset( $settings['postsPerPage'] ) && ( ! is_int( $settings['postsPerPage'] ) || $settings['postsPerPage'] < 1 || $settings['postsPerPage'] > 100 ) ) {
			throw new \InvalidArgumentException( 'site.settings.postsPerPage must be an integer from 1 through 100.' );
		}
		if ( isset( $settings['frontPageId'] ) && 'page' !== ( $settings['showOnFront'] ?? 'page' ) ) {
			throw new \InvalidArgumentException( 'site.settings.frontPageId requires showOnFront to be "page".' );
		}
	}

	/**
	 * Validates a theme path relative to the portable source root.
	 *
	 * @param mixed $path Candidate relative path.
	 * @throws \InvalidArgumentException When the path is absolute, malformed, or traverses its root.
	 */
	private function validate_theme_path( mixed $path ): void {
		// Reject drive prefixes and control bytes in addition to absolute and traversal paths.
		if (
			! is_string( $path ) ||
			'' === trim( $path ) ||
			trim( $path ) !== $path ||
			str_starts_with( $path, '/' ) ||
			preg_match( '/^[A-Za-z]:/', $path ) ||
			str_contains( $path, '\\' ) ||
			preg_match( '/[\x00-\x1F\x7F]/', $path )
		) {
			throw new \InvalidArgumentException(
				'theme.path must be a safe relative path from the portable source root.'
			);
		}

		$segments = explode( '/', $path );
		if ( in_array( $segments[0], array( '.staticberg', 'content', 'public' ), true ) ) {
			throw new \InvalidArgumentException( 'theme.path cannot replace a reserved portable source directory.' );
		}
		foreach ( $segments as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				throw new \InvalidArgumentException(
					'theme.path must not contain empty, dot, or parent-directory segments.'
				);
			}
		}
	}

	/**
	 * Ensures a source-local theme is a complete, symlink-free block theme directory.
	 *
	 * @param string $source_root Canonical portable source root.
	 * @param string $relative_path Validated path relative to the source root.
	 * @throws \InvalidArgumentException When the theme directory escapes the source or is incomplete.
	 */
	private function validate_local_theme( string $source_root, string $relative_path ): void {
		$theme_directory = $source_root;
		foreach ( explode( '/', $relative_path ) as $segment ) {
			$theme_directory .= DIRECTORY_SEPARATOR . $segment;
			if ( is_link( $theme_directory ) || ! is_dir( $theme_directory ) ) {
				throw new \InvalidArgumentException(
					'theme.path must resolve to a theme directory inside the portable source.'
				);
			}
		}

		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $theme_directory, \FilesystemIterator::SKIP_DOTS )
			);
			foreach ( $iterator as $entry ) {
				if ( $entry->isLink() || ( ! $entry->isDir() && ! $entry->isFile() ) ) {
					throw new \InvalidArgumentException( 'A local theme cannot contain symlinks or special files.' );
				}
			}
		} catch ( \UnexpectedValueException $exception ) {
			throw new \InvalidArgumentException( 'The local theme directory could not be read.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the filesystem cause internally; source diagnostics escape messages at presentation boundaries.
		}

		foreach ( array( 'style.css', 'templates/index.html' ) as $required_file ) {
			$file_path = $theme_directory . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $required_file );
			if ( is_link( $file_path ) || ! is_file( $file_path ) || ! is_readable( $file_path ) ) {
				throw new \InvalidArgumentException(
					sprintf( 'The local block theme is missing required file "%s".', $required_file ) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The filename comes from a fixed allowlist; the diagnostic adapter escapes displayed messages.
				);
			}
		}
	}

	/**
	 * Rejects unknown keys so unsupported source data cannot be silently ignored.
	 *
	 * @param array<string, mixed> $value Object data to inspect.
	 * @param string[]             $allowed Supported keys.
	 * @param string               $name   Object name used in diagnostics.
	 * @throws \InvalidArgumentException When an unrecognized key is present.
	 */
	private function assert_keys( array $value, array $allowed, string $name ): void {
		$unknown = array_diff( array_keys( $value ), $allowed );
		if ( array() !== $unknown ) {
			throw new \InvalidArgumentException(
				sprintf( '%s contains unsupported key "%s".', $name, (string) reset( $unknown ) ) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The object label is internal and the supplied key is escaped by the diagnostic presentation layer.
			);
		}
	}
}
