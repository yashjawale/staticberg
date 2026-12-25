<?php
/**
 * Local filesystem operations for portable source trees.
 *
 * @package Staticberg
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- This is the only class that touches the filesystem; WP_Filesystem needs a loaded WordPress and would make source handling untestable without it.

namespace Staticberg\Source;

/**
 * Wraps native filesystem calls so failures always become typed exceptions.
 */
final class SourceFilesystem {
	/**
	 * Creates a directory, including missing parents.
	 *
	 * @param string $path Directory to create.
	 * @throws SourceException With code `io_error` when the directory cannot be created.
	 */
	public static function make_directory( string $path ): void {
		if ( ! is_dir( $path ) && ! mkdir( $path, 0755, true ) && ! is_dir( $path ) ) {
			throw SourceException::create( 'io_error', __( 'The directory could not be created.', 'staticberg' ), $path );
		}
	}

	/**
	 * Reads a whole file.
	 *
	 * @param string $path File to read.
	 * @return string File contents.
	 * @throws SourceException With code `io_error` when the file cannot be read.
	 */
	public static function read_file( string $path ): string {
		$contents = is_file( $path ) && is_readable( $path ) ? file_get_contents( $path ) : false;
		if ( false === $contents ) {
			throw SourceException::create( 'io_error', __( 'The file could not be read.', 'staticberg' ), $path );
		}

		return $contents;
	}

	/**
	 * Writes a file, creating parent directories.
	 *
	 * @param string $path     File to write.
	 * @param string $contents File contents.
	 * @throws SourceException With code `io_error` when the file cannot be written.
	 */
	public static function write_file( string $path, string $contents ): void {
		self::make_directory( dirname( $path ) );
		if ( false === file_put_contents( $path, $contents ) ) {
			throw SourceException::create( 'io_error', __( 'The file could not be written.', 'staticberg' ), $path );
		}
	}

	/**
	 * Copies a file, creating parent directories. The destination must not exist.
	 *
	 * @param string $from Existing file.
	 * @param string $to   New file.
	 * @throws SourceException With code `io_error` when the copy fails or would overwrite a file.
	 */
	public static function copy_file( string $from, string $to ): void {
		self::make_directory( dirname( $to ) );
		if ( file_exists( $to ) ) {
			throw SourceException::create( 'io_error', __( 'A file already exists here, so it was not overwritten.', 'staticberg' ), $to );
		}
		// Asked first, because copy() into a folder that cannot be written to also raises a PHP warning.
		if ( ! is_writable( dirname( $to ) ) || ! copy( $from, $to ) ) {
			throw SourceException::create( 'io_error', __( 'The file could not be copied. Check that the folder can be written to.', 'staticberg' ), $to );
		}
	}

	/**
	 * Finds what would stop a file from being created, without creating anything.
	 *
	 * @param string $path File to be created, possibly below directories that do not exist yet.
	 * @return string|null The nearest existing ancestor when it is not a writable directory, or null.
	 */
	public static function blocked_directory( string $path ): ?string {
		$directory = dirname( $path );
		while ( ! file_exists( $directory ) && dirname( $directory ) !== $directory ) {
			$directory = dirname( $directory );
		}

		return is_dir( $directory ) && is_writable( $directory ) ? null : $directory;
	}

	/**
	 * Moves a file or directory to a path that does not exist yet.
	 *
	 * @param string $from Existing path.
	 * @param string $to   New path.
	 * @throws SourceException With code `io_error` when the destination exists or the move fails.
	 */
	public static function rename( string $from, string $to ): void {
		if ( file_exists( $to ) || is_link( $to ) || ! rename( $from, $to ) ) {
			throw SourceException::create( 'io_error', __( 'The path could not be moved into place.', 'staticberg' ), $to );
		}
	}

	/**
	 * Lists every regular file below a directory, sorted by relative path.
	 *
	 * @param string        $directory Existing directory.
	 * @param \Closure|null $included  Receives a relative path; returning false skips the entry and, for a directory, everything in it.
	 * @return array<string, string> Relative `/`-separated path => absolute path.
	 * @throws SourceException With code `invalid_path` when the tree contains a symlink or special file.
	 */
	public static function list_files( string $directory, ?\Closure $included = null ): array {
		$files = array();
		if ( ! is_dir( $directory ) ) {
			return $files;
		}

		$prefix   = rtrim( $directory, '/\\' ) . DIRECTORY_SEPARATOR;
		$relative = static fn( \SplFileInfo $entry ): string => str_replace( DIRECTORY_SEPARATOR, '/', substr( $entry->getPathname(), strlen( $prefix ) ) );
		$tree     = new \RecursiveDirectoryIterator( $directory, \FilesystemIterator::SKIP_DOTS );
		if ( null !== $included ) {
			// Filtering before recursion means a skipped directory is never entered, so symlinks inside it do not matter.
			$tree = new \RecursiveCallbackFilterIterator( $tree, static fn( \SplFileInfo $entry ): bool => $included( $relative( $entry ) ) );
		}
		foreach ( new \RecursiveIteratorIterator( $tree ) as $entry ) {
			$path = $relative( $entry );
			// A symlink could point outside the tree, so source trees never contain one.
			if ( $entry->isLink() || ! $entry->isFile() ) {
				throw SourceException::create( 'invalid_path', __( 'Symlinks and special files are not allowed in source.', 'staticberg' ), $path );
			}
			$files[ $path ] = $entry->getPathname();
		}
		ksort( $files, SORT_STRING );

		return $files;
	}

	/**
	 * Deletes a file or directory tree without following symlinks. A missing path is not an error.
	 *
	 * @param string $path Path to delete.
	 * @throws SourceException With code `io_error` when something cannot be deleted.
	 */
	public static function remove_tree( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			if ( ! unlink( $path ) ) {
				throw SourceException::create( 'io_error', __( 'The file could not be deleted.', 'staticberg' ), $path );
			}
			return;
		}
		if ( ! is_dir( $path ) ) {
			return;
		}

		// A file can appear while the tree is being deleted: another request rewriting a guard file, or a shared
		// filesystem listing it late. Sweep again a few times before giving up.
		for ( $sweep = 1; $sweep <= 3; ++$sweep ) {
			self::remove_contents( $path );
			// Looked at first, because rmdir() on a directory with something in it also raises a PHP warning.
			if ( self::is_empty_directory( $path ) && rmdir( $path ) ) {
				return;
			}
		}

		throw SourceException::create( 'io_error', __( 'The directory could not be deleted.', 'staticberg' ), $path );
	}

	/**
	 * Deletes what a directory holds, deepest entries first.
	 *
	 * @param string $directory Existing directory.
	 * @throws SourceException With code `io_error` when something cannot be deleted.
	 */
	private static function remove_contents( string $directory ): void {
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $directory, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $entry ) {
			$is_directory = $entry->isDir() && ! $entry->isLink();
			// One that gained a file since it was listed is left for the next sweep.
			if ( $is_directory && ! self::is_empty_directory( $entry->getPathname() ) ) {
				continue;
			}
			if ( ! ( $is_directory ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() ) ) ) {
				throw SourceException::create( 'io_error', __( 'The path could not be deleted.', 'staticberg' ), $entry->getPathname() );
			}
		}
	}

	/**
	 * Tells whether a directory holds nothing.
	 *
	 * @param string $directory Existing directory.
	 * @return bool True when it has no entries.
	 */
	private static function is_empty_directory( string $directory ): bool {
		return ! ( new \FilesystemIterator( $directory ) )->valid();
	}
}

// phpcs:enable WordPress.WP.AlternativeFunctions
