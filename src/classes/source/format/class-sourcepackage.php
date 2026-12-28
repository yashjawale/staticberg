<?php
/**
 * Downloads a theme or plugin package and takes its files out.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Extracts one directory of a remote ZIP package, from WordPress.org or a GitHub commit.
 */
final class SourcePackage {
	/**
	 * Downloads a package and extracts its files.
	 *
	 * @param string $url          HTTPS URL of the ZIP.
	 * @param string $subdirectory Directory to take, inside the package's wrapper directory; empty for all of it.
	 * @param string $staging      New directory for the files; the caller removes it.
	 * @param string $error_code   Code of a failed download.
	 * @throws SourceException With the given code when the download fails, or an archive code.
	 */
	public static function extract( string $url, string $subdirectory, string $staging, string $error_code ): void {
		require_once ABSPATH . 'wp-admin/includes/file.php';

		$package = download_url( $url );
		if ( is_wp_error( $package ) ) {
			throw SourceException::create(
				$error_code,
				sprintf(
					/* translators: %s: error message. */
					__( 'The package could not be downloaded: %s', 'staticberg' ),
					$package->get_error_message()
				),
				$url
			);
		}

		// Both package kinds wrap everything in one directory; a Git theme or plugin may sit deeper inside it.
		$prefix = '' === $subdirectory ? '' : $subdirectory . '/';
		try {
			SourceArchive::extract(
				$package,
				$staging,
				static function ( string $name ) use ( $prefix ): ?string {
					$relative = (string) substr( $name, (int) strpos( $name, '/' ) + 1 );
					if ( ! str_contains( $name, '/' ) || ! str_starts_with( $relative, $prefix ) ) {
						return null;
					}
					$relative = substr( $relative, strlen( $prefix ) );

					// Skipped entries are never validated, so unrelated repository files cannot block an install.
					return ThemeFiles::is_included( $relative ) ? $relative : null;
				}
			);
		} finally {
			wp_delete_file( $package );
		}
	}
}
