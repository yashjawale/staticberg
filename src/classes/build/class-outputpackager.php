<?php
/**
 * Packages static output independently of rendering and admin behavior.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Traits\Singleton;

/**
 * Creates ZIP archives from completed static output directories.
 */
final class OutputPackager {
	use Singleton;

	/**
	 * Creates an archive containing the output directory's files at its root.
	 *
	 * @param string $output_dir Completed static output directory.
	 * @param string $archive_path New archive path.
	 * @return void
	 * @throws RenderException When output is invalid or archive creation fails.
	 * @throws \Throwable When an unexpected archive operation fails.
	 */
	public function create_zip( string $output_dir, string $archive_path ): void {
		if ( ! class_exists( '\\ZipArchive' ) || ! is_dir( $output_dir ) || file_exists( $archive_path ) ) {
			throw new RenderException( 'zip_failed', 'Static output cannot be packaged as a ZIP archive.' );
		}

		$archive = new \ZipArchive();
		if ( true !== $archive->open( $archive_path, \ZipArchive::CREATE | \ZipArchive::EXCL ) ) {
			throw new RenderException( 'zip_failed', 'The ZIP archive could not be opened for writing.' );
		}

		try {
			$root       = realpath( $output_dir );
			$iterator   = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $output_dir, \FilesystemIterator::SKIP_DOTS ) );
			$file_count = 0;
			foreach ( $iterator as $file ) {
				if ( ! $file->isFile() || $file->isLink() ) {
					continue;
				}
				$path = $file->getRealPath();
				if ( false === $root || false === $path || ! str_starts_with( $path, trailingslashit( $root ) ) ) {
					throw new RenderException( 'unsafe_output_path', 'The static output contains a file outside its allowed directory.' );
				}
				$relative_path = ltrim( substr( $path, strlen( trailingslashit( $root ) ) ), '/\\' );
				if ( ! $archive->addFile( $path, $relative_path ) ) {
					throw new RenderException( 'zip_failed', 'A static output file could not be added to the ZIP archive.' );
				}
				++$file_count;
			}

			if ( 0 === $file_count ) {
				throw new RenderException( 'empty_output', 'The static output directory is empty.' );
			}
		} catch ( \Throwable $exception ) {
			$archive->close();
			if ( file_exists( $archive_path ) ) {
				wp_delete_file( $archive_path );
			}
			if ( $exception instanceof RenderException ) {
				throw $exception;
			}
			// Preserve the internal cause; it is not rendered to a user here.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The exception is chained for diagnostics and its message is not rendered.
			throw new RenderException( 'zip_failed', 'The static output ZIP could not be completed.', $exception );
		}

		if ( ! $archive->close() ) {
			if ( file_exists( $archive_path ) ) {
				wp_delete_file( $archive_path );
			}
			throw new RenderException( 'zip_failed', 'The static output ZIP could not be finalized.' );
		}
	}
}
