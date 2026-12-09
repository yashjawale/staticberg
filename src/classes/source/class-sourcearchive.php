<?php
/**
 * Creates and safely extracts portable source ZIP archives.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Packs a source directory into a ZIP and unpacks untrusted ZIPs without trusting their entry names or sizes.
 */
final class SourceArchive {
	/**
	 * Most entries accepted from an archive.
	 *
	 * @var int
	 */
	private const MAX_ENTRIES = 20000;

	/**
	 * Largest uncompressed size accepted for one entry, in bytes.
	 *
	 * @var int
	 */
	private const MAX_ENTRY_BYTES = 104857600;

	/**
	 * Largest total uncompressed size accepted for an archive, in bytes.
	 *
	 * @var int
	 */
	private const MAX_TOTAL_BYTES = 536870912;

	/**
	 * Zips a directory. Files are stored at the archive root, so `.staticberg/site.json` is a top-level entry.
	 *
	 * @param string $directory    Existing source directory.
	 * @param string $archive_path New ZIP path; it must not exist.
	 * @throws SourceException With code `io_error` when the ZIP cannot be created.
	 */
	public static function create( string $directory, string $archive_path ): void {
		$archive = new \ZipArchive();
		if ( file_exists( $archive_path ) || true !== $archive->open( $archive_path, \ZipArchive::CREATE | \ZipArchive::EXCL ) ) {
			throw SourceException::create( 'io_error', __( 'The ZIP file could not be created.', 'staticberg' ), $archive_path );
		}

		$complete = false;
		try {
			foreach ( SourceFilesystem::list_files( $directory ) as $relative => $absolute ) {
				if ( ! $archive->addFile( $absolute, $relative ) ) {
					throw SourceException::create( 'io_error', __( 'The file could not be added to the ZIP.', 'staticberg' ), $relative );
				}
			}
			if ( ! $archive->close() ) {
				throw SourceException::create( 'io_error', __( 'The ZIP file could not be finished.', 'staticberg' ), $archive_path );
			}
			$complete = true;
		} finally {
			// Never leave a partial archive that could be mistaken for a complete snapshot.
			if ( ! $complete ) {
				SourceFilesystem::remove_tree( $archive_path );
			}
		}
	}

	/**
	 * Extracts a ZIP into a new directory after checking every entry.
	 *
	 * Extraction is done by hand rather than with `ZipArchive::extractTo()` so entry names, symlinks, and the
	 * real number of bytes written are all checked. A failed extraction removes the directory it created.
	 *
	 * @param string        $archive_path Existing ZIP.
	 * @param string        $directory    New directory; it must not exist.
	 * @param \Closure|null $target       Receives an entry name and returns the path to extract it to, or null to skip it unchecked.
	 * @throws SourceException With code `invalid_archive` for unsafe or oversized archives, or `io_error` for filesystem failures.
	 */
	public static function extract( string $archive_path, string $directory, ?\Closure $target = null ): void {
		$archive = new \ZipArchive();
		if ( true !== $archive->open( $archive_path, \ZipArchive::RDONLY ) ) {
			throw SourceException::create( 'invalid_archive', __( 'The file is not a readable ZIP archive.', 'staticberg' ), $archive_path );
		}
		if ( file_exists( $directory ) ) {
			throw SourceException::create( 'io_error', __( 'The extraction directory already exists.', 'staticberg' ), $directory );
		}

		SourceFilesystem::make_directory( $directory );
		$complete = false;
		try {
			foreach ( self::inspect( $archive, $target ) as $path => $entry ) {
				self::extract_entry( $archive, $entry['name'], $entry['size'], $directory . '/' . $path );
			}
			$complete = true;
		} finally {
			$archive->close();
			if ( ! $complete ) {
				SourceFilesystem::remove_tree( $directory );
			}
		}
	}

	/**
	 * Runs a callback on a source given as a directory or as a ZIP, which is unpacked only for the duration.
	 *
	 * @param string   $source_path Source directory or ZIP file.
	 * @param \Closure $use_source  Receives the directory holding the source and returns the result.
	 * @return mixed Whatever the callback returns.
	 * @throws SourceException With code `io_error` when the path does not exist, or `invalid_archive` for an unsafe ZIP.
	 */
	public static function with_directory( string $source_path, \Closure $use_source ): mixed {
		if ( is_dir( $source_path ) ) {
			return $use_source( $source_path );
		}
		if ( ! is_file( $source_path ) ) {
			throw SourceException::create( 'io_error', __( 'The source must be an existing directory or ZIP file.', 'staticberg' ), $source_path );
		}

		// WordPress's temporary directory honors host configuration; unit tests run without WordPress.
		$temporary = function_exists( 'get_temp_dir' ) ? get_temp_dir() : sys_get_temp_dir();
		$extracted = rtrim( $temporary, '/\\' ) . '/staticberg-source-' . bin2hex( random_bytes( 8 ) );
		try {
			self::extract( $source_path, $extracted );

			return $use_source( $extracted );
		} finally {
			SourceFilesystem::remove_tree( $extracted );
		}
	}

	/**
	 * Validates every entry before anything is written.
	 *
	 * @param \ZipArchive   $archive Open archive.
	 * @param \Closure|null $target  Maps entry names to extraction paths; see {@see self::extract()}.
	 * @return array<string, array{name: string, size: int}> Entry name and declared size by extraction path; directory entries are implied by file paths.
	 * @throws SourceException With code `invalid_archive` when an entry is unsafe, duplicated, or too large.
	 */
	private static function inspect( \ZipArchive $archive, ?\Closure $target ): array {
		$count = $archive->count();
		if ( $count < 1 || $count > self::MAX_ENTRIES ) {
			throw SourceException::create( 'invalid_archive', __( 'The ZIP has no entries or too many entries.', 'staticberg' ) );
		}

		$files = array();
		$seen  = array();
		$total = 0;
		for ( $index = 0; $index < $count; ++$index ) {
			$name = (string) $archive->getNameIndex( $index );
			if ( str_ends_with( $name, '/' ) ) {
				continue;
			}
			$path = null === $target ? $name : $target( $name );
			if ( null === $path ) {
				continue;
			}
			// A path that is safe on every OS also cannot traverse out of the extraction directory.
			SourcePath::assert_safe( $path );

			$folded = mb_strtolower( $path );
			if ( isset( $seen[ $folded ] ) ) {
				throw SourceException::create( 'invalid_archive', __( 'The ZIP contains the same path twice, possibly differing only in letter case.', 'staticberg' ), $name );
			}
			$seen[ $folded ] = true;

			$operating_system = 0;
			$attributes       = 0;
			// UNIX mode bits 0120000 mark a symlink; other special types are equally unwelcome.
			if ( $archive->getExternalAttributesIndex( $index, $operating_system, $attributes ) && \ZipArchive::OPSYS_UNIX === $operating_system && in_array( ( $attributes >> 16 ) & 0170000, array( 0120000, 0010000, 0020000, 0060000, 0140000 ), true ) ) {
				throw SourceException::create( 'invalid_archive', __( 'The ZIP contains a symlink or special file.', 'staticberg' ), $name );
			}

			$stat   = $archive->statIndex( $index );
			$size   = is_array( $stat ) ? (int) $stat['size'] : -1;
			$total += $size;
			if ( $size < 0 || $size > self::MAX_ENTRY_BYTES || $total > self::MAX_TOTAL_BYTES ) {
				throw SourceException::create( 'invalid_archive', __( 'The ZIP entry is larger than the extraction limits allow.', 'staticberg' ), $name );
			}
			$files[ $path ] = array(
				'name' => $name,
				'size' => $size,
			);
		}

		return $files;
	}

	/**
	 * Extracts one validated file, copying at most its declared size.
	 *
	 * @param \ZipArchive $archive     Open archive.
	 * @param string      $name        Entry name.
	 * @param int         $size        Declared uncompressed size.
	 * @param string      $destination Absolute destination path.
	 * @throws SourceException With code `invalid_archive` when the real size differs from the declared size, or `io_error`.
	 */
	private static function extract_entry( \ZipArchive $archive, string $name, int $size, string $destination ): void {
		$input = $archive->getStream( $name );
		if ( false === $input ) {
			throw SourceException::create( 'invalid_archive', __( 'The ZIP entry could not be read.', 'staticberg' ), $name );
		}

		SourceFilesystem::make_directory( dirname( $destination ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streams a bounded entry to disk without loading it into memory; WP_Filesystem has no streaming API.
		$output = fopen( $destination, 'xb' );
		if ( false === $output ) {
			throw SourceException::create( 'io_error', __( 'The file could not be created.', 'staticberg' ), $name );
		}

		// Read one byte past the declared size so an archive that lies about it is detected rather than expanded.
		$copied = stream_copy_to_stream( $input, $output, $size + 1 );
		fclose( $input ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the stream opened above.
		fclose( $output ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the stream opened above.
		if ( $copied !== $size ) {
			throw SourceException::create( 'invalid_archive', __( 'The ZIP entry does not match its declared size.', 'staticberg' ), $name );
		}
	}
}
