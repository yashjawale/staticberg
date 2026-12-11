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
}
