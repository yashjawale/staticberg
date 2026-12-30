<?php
/**
 * Downloads a theme or plugin package and has WordPress install it.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Handles a remote ZIP package, from WordPress.org or a GitHub release, with WordPress's own installer.
 */
final class SourcePackage {
	/**
	 * Downloads a package into a temporary file and checks it is the pinned one.
	 *
	 * @param string $url        HTTPS URL of the ZIP.
	 * @param string $error_code Code of a failed download.
	 * @param string $sha256     Expected SHA-256 of the ZIP, or empty when nothing pins it.
	 * @return string Path of the file, which the caller deletes.
	 * @throws SourceException With the given code when the download fails or gives another file.
	 */
	public static function download( string $url, string $error_code, string $sha256 = '' ): string {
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
		if ( '' !== $sha256 && hash_file( 'sha256', $package ) !== $sha256 ) {
			wp_delete_file( $package );
			throw SourceException::create( $error_code, __( 'The downloaded file is not the one that was recorded: its SHA-256 differs. It was probably replaced on GitHub.', 'staticberg' ), $url );
		}

		return $package;
	}

	/**
	 * Downloads a package and installs it with WordPress's installer, as the Plugins and Themes screens do.
	 *
	 * @param string   $type       `plugin` or `theme`.
	 * @param string   $url        HTTPS URL of the ZIP.
	 * @param string   $sha256     Expected SHA-256 of the ZIP, or empty when nothing pins it.
	 * @param string   $slug       Directory to install into.
	 * @param \Closure $check      `fn( string $directory ): void` that sees the unpacked files and throws to refuse them.
	 * @param bool     $overwrite  Whether to replace the installed directory.
	 * @param string   $error_code Code of a failed download, or an installation WordPress refuses or cannot do.
	 * @throws SourceException With the given code, or whatever the check throws. Nothing installed is changed then.
	 */
	public static function install( string $type, string $url, string $sha256, string $slug, \Closure $check, bool $overwrite, string $error_code ): void {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/theme.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		$package  = self::download( $url, $error_code, $sha256 );
		$skin     = new \WP_Ajax_Upgrader_Skin();
		$upgrader = 'theme' === $type ? new \Theme_Upgrader( $skin ) : new \Plugin_Upgrader( $skin );
		$refusal  = null;
		// Runs on the unpacked files, after WordPress's own checks and before anything installed is touched.
		$prepare = static function ( $source, $remote_source, $current ) use ( $upgrader, $slug, $check, &$refusal ) {
			if ( $current !== $upgrader || is_wp_error( $source ) ) {
				return $source;
			}
			try {
				$source = self::prepare( $source, $remote_source, $slug, $check );
			} catch ( SourceException $exception ) {
				$refusal = $exception;

				return new \WP_Error( 'staticberg_refused', $exception->get_explanation() );
			}

			return $source;
		};

		add_filter( 'upgrader_source_selection', $prepare, 20, 3 );
		try {
			$result = $upgrader->install( $package, array( 'overwrite_package' => $overwrite ) );
		} finally {
			remove_filter( 'upgrader_source_selection', $prepare, 20 );
			wp_delete_file( $package );
		}

		if ( null !== $refusal ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Already a typed exception, escaped where it is shown.
			throw $refusal;
		}
		if ( true !== $result ) {
			$error = is_wp_error( $result ) ? $result : $skin->get_errors();
			// WordPress puts the useful half of a refused package in the error's data.
			$detail  = $error->get_error_data();
			$message = trim( $error->get_error_message() . ( is_string( $detail ) ? ' ' . $detail : '' ) );

			throw SourceException::create( $error_code, '' === $message ? __( 'WordPress could not write the files. Check that it can write to the folder.', 'staticberg' ) : wp_strip_all_tags( $message ), $slug );
		}
	}

	/**
	 * Makes an unpacked package ready to be moved into place, or refuses it.
	 *
	 * @param string   $source        Unpacked folder, as WordPress's filesystem sees it.
	 * @param string   $remote_source Directory the package was unpacked into.
	 * @param string   $slug          Directory it will be installed into.
	 * @param \Closure $check         `fn( string $directory ): void` that sees the files and throws to refuse them.
	 * @return string The folder under its new name.
	 * @throws SourceException With code `io_error`, or whatever the check throws.
	 */
	public static function prepare( string $source, string $remote_source, string $slug, \Closure $check ): string {
		global $wp_filesystem;

		$source = self::name_folder( $source, $remote_source, $slug );
		self::drop_excluded( $source );
		// The same translation WordPress uses, for hosts where its filesystem sees other paths.
		$check( untrailingslashit( str_replace( $wp_filesystem->wp_content_dir(), trailingslashit( WP_CONTENT_DIR ), $source ) ) );

		return $source;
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
			// macOS adds a second directory of metadata to the ZIPs it makes, which WordPress skips too.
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

	/**
	 * Names the unpacked folder after the slug, since WordPress installs into a directory of the folder's name.
	 *
	 * @param string $source        Unpacked folder, as WordPress's filesystem sees it.
	 * @param string $remote_source Directory the package was unpacked into.
	 * @param string $slug          Wanted name.
	 * @return string The folder under its new name.
	 * @throws SourceException With code `io_error` when it cannot be renamed.
	 */
	private static function name_folder( string $source, string $remote_source, string $slug ): string {
		global $wp_filesystem;

		$source = untrailingslashit( $source );
		// A package without a folder is unpacked straight into the working directory, which is then renamed itself.
		$parent = untrailingslashit( $remote_source ) === $source ? dirname( $source ) : untrailingslashit( $remote_source );
		$target = $parent . '/' . $slug;
		if ( $source !== $target && ! $wp_filesystem->move( $source, $target, true ) ) {
			throw SourceException::create( 'io_error', __( 'The unpacked folder could not be renamed.', 'staticberg' ), $slug );
		}

		return trailingslashit( $target );
	}

	/**
	 * Removes hidden files and `node_modules` before installing, as source never carries them.
	 *
	 * Keeping them would also make the install look like a Git checkout that must not be replaced.
	 *
	 * @param string $directory Unpacked folder, as WordPress's filesystem sees it.
	 */
	private static function drop_excluded( string $directory ): void {
		global $wp_filesystem;

		foreach ( (array) $wp_filesystem->dirlist( $directory, true ) as $name => $entry ) {
			$path = trailingslashit( $directory ) . $name;
			if ( ! PackageFiles::is_included( (string) $name ) ) {
				$wp_filesystem->delete( $path, true );
			} elseif ( 'd' === $entry['type'] ) {
				self::drop_excluded( $path );
			}
		}
	}
}
