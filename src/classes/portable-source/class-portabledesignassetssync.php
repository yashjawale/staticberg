<?php
/**
 * Synchronizes local uploads referenced by portable global styles.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

/**
 * Copies only referenced local font/design files; theme-provided files remain theme dependencies.
 */
final class PortableDesignAssetsSync {
	private const TOKEN_PATTERN = '#staticberg-public://(fonts|uploads)/([^\s"\'<>),;]+)#';

	/**
	 * Makes workspace upload URLs portable throughout theme customizations.
	 *
	 * @param array<string, mixed> $source Portable source snapshot, mutated in place.
	 * @param string|null          $source_directory Existing source root, used for conflict checks.
	 * @return array<string, string> Public-relative paths mapped to local file paths.
	 * @throws \InvalidArgumentException When a referenced local file is missing, unsafe, or conflicts with source bytes.
	 */
	public function merge_export( array &$source, ?string $source_directory = null ): array {
		if ( ! isset( $source['themeCustomizations'] ) || ! is_array( $source['themeCustomizations'] ) ) {
			return array();
		}
		$uploads                       = wp_upload_dir();
		$fonts                         = function_exists( 'wp_get_font_dir' ) ? wp_get_font_dir() : array();
		$files                         = array();
		$root                          = $source['themeCustomizations'];
		$source['themeCustomizations'] = $this->walk_strings(
			$root,
			function ( string $value ) use ( $uploads, $fonts, $source_directory, &$files ): string {
				// Find absolute URLs in customization values; only URLs beneath WordPress asset roots are rewritten.
				return preg_replace_callback(
					'~https?://[^\s"\'<>(),]+~i',
					function ( array $matched ) use ( $uploads, $fonts, $source_directory, &$files ): string {
						$url = $matched[0];
						foreach ( array(
							'fonts'   => $fonts,
							'uploads' => $uploads,
						) as $kind => $directory ) {
							$base_url = $directory['url'] ?? $directory['baseurl'] ?? null;
							$base_dir = $directory['basedir'] ?? null;
							$relative = is_string( $base_url ) && is_string( $base_dir ) ? $this->relative_path( $url, $base_url ) : null;
							if ( null === $relative ) {
								continue;
							}
							$file = $base_dir . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $relative );
							$real = realpath( $file );
							$base = realpath( $base_dir );
							if ( false === $real || false === $base || ! is_file( $real ) || is_link( $file ) || ! str_starts_with( $real, rtrim( $base, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR ) ) {
								throw new \InvalidArgumentException( 'A local design asset referenced by theme customizations is missing or unsafe.' );
							}
							$public_path     = 'design/' . $kind . '/' . $relative;
							$existing_public = null === $source_directory ? null : rtrim( $source_directory, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $public_path );
							if ( null !== $existing_public && ( file_exists( $existing_public ) || is_link( $existing_public ) ) ) {
								$existing_real = realpath( $existing_public );
								if ( is_link( $existing_public ) || false === $existing_real || ! is_file( $existing_real ) || ! hash_equals( hash_file( 'sha256', $real ), hash_file( 'sha256', $existing_real ) ) ) {
									throw new \InvalidArgumentException( 'A portable design asset conflicts with the existing source file; export will not replace it.' );
								}
							}
							$files[ $public_path ] = $real;
							return 'staticberg-public://' . $kind . '/' . $relative;
						}
						return $url;
					},
					$value
				);
			}
		);
		$source['themeCustomizations'] = ( new PortableThemeCustomizations() )->validate( $source['themeCustomizations'] );
		return $files;
	}

	/**
	 * Validates portable asset tokens throughout customizations and plans conflict-checked uploads.
	 *
	 * @param array<string, mixed>|null $customizations Portable theme customizations.
	 * @param string|null               $source_directory Source directory for local public files.
	 * @return array{customizations: array<string, mixed>|null, files: array<string, array{source: string, target: string, url: string}>} Import plan.
	 * @throws \InvalidArgumentException When a token or referenced source file is invalid.
	 */
	public function prepare_import( ?array $customizations, ?string $source_directory ): array {
		if ( null === $customizations ) {
			return array(
				'customizations' => $customizations,
				'files'          => array(),
			);
		}
		$customizations = ( new PortableThemeCustomizations() )->validate( $customizations );
		$font_dir       = function_exists( 'wp_font_dir' ) ? wp_font_dir() : wp_upload_dir();
		$uploads        = wp_upload_dir();
		$files          = array();
		$customizations = $this->walk_strings(
			$customizations,
			function ( string $value ) use ( $source_directory, $font_dir, $uploads, &$files ): string {
				// Resolve only the declared staticberg-public token form into source files.
				return preg_replace_callback(
					self::TOKEN_PATTERN,
					function ( array $matched ) use ( $source_directory, $font_dir, $uploads, &$files ): string {
						$kind     = $matched[1];
						$relative = rawurldecode( $matched[2] );
						if ( null === $source_directory || ! $this->safe_relative_path( $relative ) ) {
							throw new \InvalidArgumentException( 'A portable design asset token has no safe source file.' );
						}
						$public_relative = 'design/' . $kind . '/' . $relative;
						$source_path     = rtrim( $source_directory, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $public_relative );
						$source_real     = realpath( $source_path );
						$public_root     = realpath( $source_directory . DIRECTORY_SEPARATOR . 'public' );
						if ( false === $source_real || false === $public_root || ! is_file( $source_real ) || is_link( $source_path ) || ! str_starts_with( $source_real, rtrim( $public_root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR ) ) {
							throw new \InvalidArgumentException( 'A portable design asset is missing or outside public/.' );
						}
						$directory = 'fonts' === $kind ? $font_dir : $uploads;
						$target    = rtrim( $directory['basedir'], DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $relative );
						if ( file_exists( $target ) || is_link( $target ) ) {
							if ( is_link( $target ) || ! is_file( $target ) || ! hash_equals( hash_file( 'sha256', $source_real ), hash_file( 'sha256', $target ) ) ) {
								throw new \InvalidArgumentException( 'A portable design asset conflicts with an existing workspace file.' );
							}
						} else {
							$files[ $target ] = array(
								'source' => $source_real,
								'target' => $target,
								'url'    => trailingslashit( $directory['url'] ?? $directory['baseurl'] ) . str_replace( '%2F', '/', implode( '/', array_map( 'rawurlencode', explode( '/', $relative ) ) ) ),
							);
						}
						return $files[ $target ]['url'] ?? trailingslashit( $directory['url'] ?? $directory['baseurl'] ) . $relative;
					},
					$value
				);
			}
		);
		return array(
			'customizations' => ( new PortableThemeCustomizations() )->validate( $customizations ),
			'files'          => array_values( $files ),
		);
	}

	/**
	 * Copies planned files into uploads without replacing content and tracks new targets.
	 *
	 * @param array<string, mixed> $plan Prepared import plan.
	 * @param string[]             $created Newly copied target paths, updated for outer transaction rollback.
	 * @throws \RuntimeException When a required design asset cannot be copied.
	 */
	public function apply_import( array $plan, array &$created ): void {
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! WP_Filesystem() ) {
			throw new \RuntimeException( 'WordPress could not initialize its filesystem for local design assets.' );
		}
		global $wp_filesystem;
		foreach ( $plan['files'] as $file ) {
			if ( file_exists( $file['target'] ) || is_link( $file['target'] ) || ! wp_mkdir_p( dirname( $file['target'] ) ) ) {
				throw new \RuntimeException( 'A local design asset could not be copied into the WordPress workspace.' );
			}
			$created[] = $file['target'];
			if ( ! $wp_filesystem->copy( $file['source'], $file['target'], false, FS_CHMOD_FILE ) ) {
				throw new \RuntimeException( 'A local design asset could not be copied into the WordPress workspace.' );
			}
		}
	}

	/**
	 * Removes files created by the matching import attempt.
	 *
	 * @param string[] $created Newly copied file paths.
	 * @return bool Whether every created file was removed.
	 */
	public function rollback( array $created ): bool {
		global $wp_filesystem;
		if ( array() === $created ) {
			return true;
		}
		if ( ! is_object( $wp_filesystem ) || ! method_exists( $wp_filesystem, 'delete' ) ) {
			return false;
		}
		$success = true;
		foreach ( array_reverse( $created ) as $path ) {
			if ( file_exists( $path ) && ! $wp_filesystem->delete( $path, false, 'f' ) ) {
				$success = false;
			}
		}
		return $success;
	}

	/**
	 * Recursively applies a string transformation while preserving JSON list/object structure.
	 *
	 * @param mixed    $value JSON-compatible value.
	 * @param callable $transform String transformer.
	 * @return mixed Transformed value.
	 */
	private function walk_strings( mixed $value, callable $transform ): mixed {
		if ( is_string( $value ) ) {
			return $transform( $value );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $child ) {
				$value[ $key ] = $this->walk_strings( $child, $transform );
			}
		}
		return $value;
	}

	/**
	 * Resolves a URL to a safe path relative to a matching local asset directory URL.
	 *
	 * @param string $url Candidate URL.
	 * @param string $base_url Local directory URL.
	 * @return string|null Safe relative path.
	 */
	private function relative_path( string $url, string $base_url ): ?string {
		$target = wp_parse_url( $url );
		$base   = wp_parse_url( $base_url );
		if ( ! is_array( $target ) || ! is_array( $base ) || strtolower( (string) ( $target['host'] ?? '' ) ) !== strtolower( (string) ( $base['host'] ?? '' ) ) || strtolower( (string) ( $target['scheme'] ?? '' ) ) !== strtolower( (string) ( $base['scheme'] ?? '' ) ) || (int) ( $target['port'] ?? 0 ) !== (int) ( $base['port'] ?? 0 ) ) {
			return null;
		}
		$base_path = trailingslashit( (string) ( $base['path'] ?? '/' ) );
		$path      = (string) ( $target['path'] ?? '' );
		if ( ! str_starts_with( $path, $base_path ) ) {
			return null;
		}
		$relative = rawurldecode( substr( $path, strlen( $base_path ) ) );
		return $this->safe_relative_path( $relative ) ? $relative : null;
	}

	/**
	 * Rejects absolute, traversal, encoded-separator, and empty path segments.
	 *
	 * @param string $path Candidate relative path.
	 * @return bool Whether path is safe.
	 */
	private function safe_relative_path( string $path ): bool {
		if ( '' === $path || str_contains( $path, '\\' ) || str_contains( $path, "\0" ) || str_starts_with( $path, '/' ) ) {
			return false;
		}
		foreach ( explode( '/', $path ) as $segment ) {
			// Restrict each decoded asset path segment to portable filename characters.
			if ( '' === $segment || '.' === $segment || '..' === $segment || ! preg_match( '/^[A-Za-z0-9._ -]+$/', $segment ) ) {
				return false;
			}
		}
		return true;
	}
}
