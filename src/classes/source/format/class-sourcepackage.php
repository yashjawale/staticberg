<?php
/**
 * Downloads a theme or plugin package and takes its files out.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Extracts a remote ZIP package, from WordPress.org or a GitHub release.
 */
final class SourcePackage {
	/**
	 * Downloads a package into a temporary file.
	 *
	 * @param string $url        HTTPS URL of the ZIP.
	 * @param string $error_code Code of a failed download.
	 * @return string Path of the file, which the caller deletes.
	 * @throws SourceException With the given code when the download fails.
	 */
	public static function download( string $url, string $error_code ): string {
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

		return $package;
	}

	/**
	 * Downloads a package and extracts its files.
	 *
	 * @param string $url        HTTPS URL of the ZIP.
	 * @param string $staging    New directory for the files; the caller removes it.
	 * @param string $error_code Code of a failed download.
	 * @param string $sha256     Expected SHA-256 of the ZIP, or empty when nothing pins it.
	 * @throws SourceException With the given code when the download fails or gives another file, or an archive code.
	 */
	public static function extract( string $url, string $staging, string $error_code, string $sha256 = '' ): void {
		$package = self::download( $url, $error_code );
		try {
			if ( '' !== $sha256 && hash_file( 'sha256', $package ) !== $sha256 ) {
				throw SourceException::create( $error_code, __( 'The downloaded file is not the one that was recorded: its SHA-256 differs. It was probably replaced on GitHub.', 'staticberg' ), $url );
			}
			$folder = self::wrapper( $package );
			$prefix = '' === $folder ? '' : $folder . '/';
			SourceArchive::extract(
				$package,
				$staging,
				static function ( string $name ) use ( $prefix ): ?string {
					$relative = str_starts_with( $name, $prefix ) ? substr( $name, strlen( $prefix ) ) : '';

					// Skipped entries are never validated, so a file that is not installed cannot block an install.
					return '' !== $relative && ! str_starts_with( $relative, '__MACOSX/' ) && ThemeFiles::is_included( $relative ) ? $relative : null;
				}
			);
		} finally {
			wp_delete_file( $package );
		}
	}

	/**
	 * Finds the directory a package wraps its files in. Release files are built both with and without one.
	 *
	 * @param string $package Path of a ZIP.
	 * @return string The one top-level directory holding every file, or empty when there is none.
	 */
	public static function wrapper( string $package ): string {
		$archive = new \ZipArchive();
		if ( true !== $archive->open( $package, \ZipArchive::RDONLY ) ) {
			return '';
		}
		$folders = array();
		$count   = $archive->count();
		for ( $index = 0; $index < $count; ++$index ) {
			$parts = explode( '/', (string) $archive->getNameIndex( $index ), 2 );
			// macOS adds a second directory of metadata to the ZIPs it makes.
			if ( '__MACOSX' === $parts[0] ) {
				continue;
			}
			if ( ! isset( $parts[1] ) ) {
				$folders = array();
				break;
			}
			$folders[ $parts[0] ] = true;
		}
		$archive->close();

		return 1 === count( $folders ) ? (string) array_key_first( $folders ) : '';
	}
}
