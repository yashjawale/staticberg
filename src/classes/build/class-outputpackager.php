<?php
/**
 * Packages static output independently of rendering and admin behavior.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Source\SourceArchive;
use Staticberg\Source\SourceException;
use Staticberg\Source\SourceFilesystem;
use Staticberg\Traits\Singleton;

/**
 * Creates ZIP archives from completed static output directories.
 */
final class OutputPackager {
	use Singleton;

	/** Most files added to an archive in one step. */
	private const STEP_FILES = 200;

	/** Bytes of output after which a step stops adding files; compression happens when the archive closes. */
	private const STEP_BYTES = 8 * 1024 * 1024;

	/**
	 * Creates an archive containing the output directory's files at its root.
	 *
	 * @param string $output_dir Completed static output directory.
	 * @param string $archive_path New archive path; a failed archive is removed.
	 * @throws RenderException With `empty_output`, `unsafe_output_path` for a symlink or special file, or `zip_failed`.
	 */
	public function create_zip( string $output_dir, string $archive_path ): void {
		if ( ! is_dir( $output_dir ) ) {
			throw new RenderException( 'zip_failed', 'Static output cannot be packaged as a ZIP archive.' );
		}

		try {
			// ZipArchive writes no file at all for an empty archive, so an empty build must fail here rather than look packaged.
			if ( array() === SourceFilesystem::list_files( $output_dir ) ) {
				throw new RenderException( 'empty_output', 'The static output directory is empty.' );
			}
			SourceArchive::create( $output_dir, $archive_path );
		} catch ( SourceException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text CLI diagnostic; the admin never renders exception text.
			throw new RenderException( 'invalid_path' === $exception->get_error_code() ? 'unsafe_output_path' : 'zip_failed', $exception->getMessage(), $exception );
		}
	}

	/**
	 * Adds the next files of an output directory to an archive, so a large site is packaged over several requests.
	 *
	 * The archive is complete only when this returns null.
	 *
	 * @param string $output_dir   Completed static output directory, which must not change between steps.
	 * @param string $archive_path Archive being built.
	 * @param int    $offset       Number of files already added; 0 starts a new archive.
	 * @return int|null Offset to continue from, or null when every file is in the archive.
	 * @throws RenderException With `empty_output`, `unsafe_output_path` for a symlink or special file, or `zip_failed`.
	 */
	public function add_to_zip( string $output_dir, string $archive_path, int $offset ): ?int {
		try {
			$files = SourceFilesystem::list_files( $output_dir );
		} catch ( SourceException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text CLI diagnostic; the admin never renders exception text.
			throw new RenderException( 'unsafe_output_path', $exception->getMessage(), $exception );
		}
		if ( array() === $files ) {
			throw new RenderException( 'empty_output', 'The static output directory is empty.' );
		}

		$archive = new \ZipArchive();
		// A first step overwrites whatever a killed process left behind.
		if ( true !== $archive->open( $archive_path, 0 === $offset ? \ZipArchive::CREATE | \ZipArchive::OVERWRITE : \ZipArchive::CREATE ) ) {
			throw new RenderException( 'zip_failed', 'The ZIP file could not be opened.' );
		}
		$bytes = 0;
		$added = 0;
		foreach ( array_slice( $files, $offset, self::STEP_FILES, true ) as $relative => $absolute ) {
			if ( ! $archive->addFile( $absolute, (string) $relative ) ) {
				throw new RenderException( 'zip_failed', 'A file could not be added to the ZIP.' );
			}
			++$added;
			$bytes += (int) filesize( $absolute );
			if ( $bytes >= self::STEP_BYTES ) {
				break;
			}
		}
		if ( ! $archive->close() ) {
			throw new RenderException( 'zip_failed', 'The ZIP file could not be finished.' );
		}

		return $offset + $added < count( $files ) ? $offset + $added : null;
	}
}
