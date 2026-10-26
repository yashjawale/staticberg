<?php
/**
 * Validates the versioned metadata at the root of a portable source tree.
 *
 * @package Staticberg
 */

namespace Staticberg;

/**
 * Applies the initial, deliberately small Staticberg source contract.
 */
final class PortableSourceValidator {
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
		$this->assert_keys( $site, array( 'title', 'language', 'timezone' ), 'site' );
		foreach ( array( 'title', 'language', 'timezone' ) as $required ) {
			if ( ! isset( $site[ $required ] ) || ! is_string( $site[ $required ] ) || '' === trim( $site[ $required ] ) ) {
				throw new \InvalidArgumentException( sprintf( 'site.%s must be a non-empty string.', $required ) );
			}
		}

		$theme = $configuration['theme'] ?? null;
		if ( ! is_array( $theme ) ) {
			throw new \InvalidArgumentException( 'site.json must contain a theme object.' );
		}
		$this->assert_keys( $theme, array( 'repository', 'subdirectory', 'ref', 'slug', 'path' ), 'theme' );
		if ( isset( $theme['slug'] ) ) {
			$this->assert_keys( $theme, array( 'slug' ), 'theme' );
			if ( ! is_string( $theme['slug'] ) || ! preg_match( '/^[a-z0-9][a-z0-9-]*$/', $theme['slug'] ) ) {
				throw new \InvalidArgumentException( 'theme.slug must be a valid WordPress.org theme directory slug.' );
			}
		} elseif ( isset( $theme['path'] ) ) {
			$this->assert_keys( $theme, array( 'path' ), 'theme' );
			$this->validate_theme_path( $theme['path'] );
		} else {
			foreach ( array( 'repository', 'ref' ) as $required ) {
				if ( ! isset( $theme[ $required ] ) || ! is_string( $theme[ $required ] ) || '' === trim( $theme[ $required ] ) ) {
					throw new \InvalidArgumentException( sprintf( 'theme.%s must be a non-empty string.', $required ) );
				}
			}
			if ( false === filter_var( $theme['repository'], FILTER_VALIDATE_URL ) || ! in_array( parse_url( $theme['repository'], PHP_URL_SCHEME ), array( 'https', 'http' ), true ) ) {
				throw new \InvalidArgumentException( 'theme.repository must be an HTTP or HTTPS URL.' );
			}
			if ( isset( $theme['subdirectory'] ) && ( ! is_string( $theme['subdirectory'] ) || '' === trim( $theme['subdirectory'] ) ) ) {
				throw new \InvalidArgumentException( 'theme.subdirectory must be a non-empty string when provided.' );
			}
		}

	}

	/**
	 * Validates a theme path relative to the portable source root.
	 *
	 * @param mixed $path Candidate relative path.
	 * @throws \InvalidArgumentException When the path is absolute, malformed, or traverses its root.
	 */
	private function validate_theme_path( mixed $path ): void {
		if ( ! is_string( $path ) || '' === trim( $path ) || $path !== trim( $path ) || str_starts_with( $path, '/' ) || preg_match( '/^[A-Za-z]:/', $path ) || str_contains( $path, '\\' ) || preg_match( '/[\x00-\x1F\x7F]/', $path ) ) {
			throw new \InvalidArgumentException( 'theme.path must be a safe relative path from the portable source root.' );
		}

		$segments = explode( '/', $path );
		foreach ( $segments as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				throw new \InvalidArgumentException( 'theme.path must not contain empty, dot, or parent-directory segments.' );
			}
		}
	}

	/**
	 * Rejects unknown keys so unsupported source data cannot be silently ignored.
	 *
	 * @param array<string, mixed> $value Object data to inspect.
	 * @param list<string>         $allowed Supported keys.
	 * @param string               $name   Object name used in diagnostics.
	 * @throws \InvalidArgumentException When an unrecognized key is present.
	 */
	private function assert_keys( array $value, array $allowed, string $name ): void {
		$unknown = array_diff( array_keys( $value ), $allowed );
		if ( array() !== $unknown ) {
			throw new \InvalidArgumentException( sprintf( '%s contains unsupported key "%s".', $name, (string) reset( $unknown ) ) );
		}
	}
}
