<?php
/**
 * Keeps portable source that is downloaded from or uploaded to the admin screen.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Source\SourceException;
use Staticberg\Source\SourceFilesystem;
use Staticberg\Traits\Singleton;

/**
 * Owns the last source download and the upload waiting to be imported, in the {@see PrivateDirectory}.
 */
final class SourceStore {
	use Singleton;

	/**
	 * Returns where a new source download is to be written.
	 *
	 * @return string Path of a ZIP that does not exist yet, inside an existing directory.
	 * @throws RenderException With `temporary_directory` when the directory cannot be created.
	 */
	public function new_source_path(): string {
		$directory = PrivateDirectory::path() . '/source';
		if ( ! wp_mkdir_p( $directory ) ) {
			throw new RenderException( 'temporary_directory', 'The private source directory could not be created.' );
		}

		return $directory . '/' . bin2hex( random_bytes( 8 ) ) . '.zip';
	}

	/**
	 * Returns the kept source download.
	 *
	 * @return string|null Path of the ZIP, or null before one was made.
	 */
	public function source_path(): ?string {
		$archives = (array) glob( PrivateDirectory::path() . '/source/*.zip' );

		return array() === $archives ? null : (string) $archives[0];
	}

	/**
	 * Keeps a new source download, with what its export reported, in place of any earlier one.
	 *
	 * @param string               $path    Path from {@see self::new_source_path()}, now written.
	 * @param array<string, mixed> $summary Counts and warnings of the export.
	 * @throws SourceException When the summary cannot be written; the new download is then removed.
	 */
	public function keep_source( string $path, array $summary ): void {
		$record = $this->summary_path( $path );
		try {
			SourceFilesystem::write_file( $record, (string) wp_json_encode( $summary ) );
		} catch ( SourceException $exception ) {
			// Without this, two downloads would be left and either one could be served.
			wp_delete_file( $path );
			throw $exception;
		}
		$directory = PrivateDirectory::path() . '/source';
		foreach ( array_merge( (array) glob( $directory . '/*.zip' ), (array) glob( $directory . '/*.json' ) ) as $file ) {
			if ( ! in_array( basename( (string) $file ), array( basename( $path ), basename( $record ) ), true ) ) {
				wp_delete_file( (string) $file );
			}
		}
	}

	/**
	 * Returns what the export of the kept download reported.
	 *
	 * @return array<string, mixed>|null Counts and warnings, or null without a download or its record.
	 */
	public function source_summary(): ?array {
		$path = $this->source_path();

		return null === $path ? null : PrivateDirectory::read_json( $this->summary_path( $path ) );
	}

	/**
	 * Names the record kept beside a source download.
	 *
	 * @param string $path Path of the ZIP.
	 * @return string Path of its summary.
	 */
	private function summary_path( string $path ): string {
		return substr( $path, 0, -strlen( '.zip' ) ) . '.json';
	}

	/**
	 * Returns where an uploaded source is kept until it is imported or discarded.
	 *
	 * @param string $id Upload ID.
	 * @return string Absolute path; it may not exist.
	 * @throws RenderException With `invalid_output_path` or `temporary_directory`.
	 */
	public function import_path( string $id ): string {
		return PrivateDirectory::path() . '/import/' . PrivateDirectory::safe_id( $id ) . '.zip';
	}

	/**
	 * Removes every uploaded source.
	 */
	public function remove_imports(): void {
		SourceFilesystem::remove_tree( PrivateDirectory::path() . '/import' );
	}
}
