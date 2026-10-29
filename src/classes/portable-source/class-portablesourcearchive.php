<?php
/**
 * Creates and safely extracts portable source ZIP archives.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

/**
 * Applies bounded, path-safe ZIP operations to validated portable source trees.
 */
final class PortableSourceArchive {
	/**
	 * Maximum number of ZIP entries accepted from an untrusted source.
	 *
	 * @var int
	 */
	private const MAX_ENTRIES = 25000;

	/**
	 * Maximum uncompressed bytes accepted for one ZIP entry.
	 *
	 * @var int
	 */
	private const MAX_ENTRY_BYTES = 104857600;

	/**
	 * Maximum total uncompressed bytes accepted from one ZIP archive.
	 *
	 * @var int
	 */
	private const MAX_ARCHIVE_BYTES = 536870912;

	/**
	 * Creates a ZIP containing only validated source files.
	 *
	 * @param string $source_directory Valid portable source directory.
	 * @param string $archive_path New ZIP destination.
	 * @throws \InvalidArgumentException When the source is invalid or destination already exists.
	 * @throws \RuntimeException When ZIP creation or publication fails.
	 */
	public function create( string $source_directory, string $archive_path ): void {
		if ( ! class_exists( '\ZipArchive' ) ) {
			throw new \RuntimeException( 'The PHP ZIP extension is required to create portable source archives.' );
		}
		if ( file_exists( $archive_path ) || is_link( $archive_path ) ) {
			throw new \InvalidArgumentException( 'The portable source archive destination must be new.' );
		}
		$parent = realpath( dirname( $archive_path ) );
		if ( false === $parent || ! is_dir( $parent ) || ! is_writable( $parent ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Check a local archive output directory before creating staging files.
			throw new \InvalidArgumentException( 'The portable source archive parent must be a writable directory.' );
		}

		$archive_path     = $parent . DIRECTORY_SEPARATOR . basename( $archive_path );
		$source_copy      = $parent . DIRECTORY_SEPARATOR . '.staticberg-archive-tree-' . bin2hex( random_bytes( 12 ) );
		$archive_temp     = $parent . DIRECTORY_SEPARATOR . '.staticberg-archive-' . bin2hex( random_bytes( 12 ) ) . '.zip';
		$source           = ( new PortableSourceReader() )->read( $source_directory );
		$local_theme      = isset( $source['configuration']['theme']['path'] )
			? rtrim( realpath( $source_directory ), DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $source['configuration']['theme']['path'] )
			: null;
		$public_directory = rtrim( realpath( $source_directory ), DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR . 'public';
		$published        = false;
		$archive          = null;
		$archive_open     = false;

		try {
			( new PortableSourceWriter() )->write( $source_copy, $source, $local_theme, is_dir( $public_directory ) ? $public_directory : null );
			$archive = new \ZipArchive();
			if ( true !== $archive->open( $archive_temp, \ZipArchive::CREATE | \ZipArchive::EXCL ) ) {
				throw new \RuntimeException( 'A temporary portable source ZIP could not be opened.' );
			}
			$archive_open = true;

			$root = realpath( $source_copy );
			if ( false === $root ) {
				throw new \RuntimeException( 'The staged portable source directory could not be resolved.' );
			}
			$prefix   = rtrim( $root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR;
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS )
			);
			$files    = array();
			foreach ( $iterator as $file ) {
				if ( $file->isLink() || ! $file->isFile() ) {
					throw new \InvalidArgumentException( 'The staged source contains a symlink or special file.' );
				}
				$path = $file->getRealPath();
				if ( false === $path || ! str_starts_with( $path, $prefix ) ) {
					throw new \InvalidArgumentException( 'A staged source file escapes its source directory.' );
				}
				$files[ str_replace( DIRECTORY_SEPARATOR, '/', substr( $path, strlen( $prefix ) ) ) ] = $path;
			}
			ksort( $files, SORT_STRING );
			foreach ( $files as $relative_path => $path ) {
				if ( ! $archive->addFile( $path, $relative_path ) ) {
					throw new \RuntimeException( 'A portable source file could not be added to the ZIP.' );
				}
			}
			if ( ! $archive->close() ) {
				$archive_open = false;
				throw new \RuntimeException( 'The portable source ZIP could not be finalized.' );
			}
			$archive_open = false;
			if ( file_exists( $archive_path ) || is_link( $archive_path ) || ! rename( $archive_temp, $archive_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Publish the completed archive atomically on the same filesystem.
				throw new \RuntimeException( 'The portable source ZIP could not be published.' );
			}
			$published = true;
		} finally {
			if ( $archive_open && $archive instanceof \ZipArchive ) {
				$archive->close();
			}
			$this->remove_tree( $source_copy );
			if ( ! $published && file_exists( $archive_temp ) ) {
				unlink( $archive_temp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this archive operation's private temporary ZIP.
			}
		}
	}

	/**
	 * Extracts and validates an archive into a new directory without using ZipArchive::extractTo().
	 *
	 * @param string $archive_path Source ZIP path.
	 * @param string $destination New extracted source directory.
	 * @throws \InvalidArgumentException When an entry is unsafe, unsupported, or exceeds size limits.
	 * @throws \RuntimeException When archive extraction or validation fails.
	 */
	public function extract( string $archive_path, string $destination ): void {
		if ( ! class_exists( '\ZipArchive' ) ) {
			throw new \RuntimeException( 'The PHP ZIP extension is required to extract portable source archives.' );
		}
		if ( ! is_file( $archive_path ) || is_link( $archive_path ) || file_exists( $destination ) || is_link( $destination ) ) {
			throw new \InvalidArgumentException( 'A readable archive and new extraction destination are required.' );
		}
		$parent = realpath( dirname( $destination ) );
		if ( false === $parent || ! is_dir( $parent ) ) {
			throw new \InvalidArgumentException( 'The extraction destination parent directory does not exist.' );
		}

		$destination = $parent . DIRECTORY_SEPARATOR . basename( $destination );
		$staging     = $parent . DIRECTORY_SEPARATOR . '.staticberg-extract-' . bin2hex( random_bytes( 12 ) );
		if ( ! mkdir( $staging, 0700 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create a private extraction staging directory beside the final destination.
			throw new \RuntimeException( 'A private source extraction directory could not be created.' );
		}

		$archive   = new \ZipArchive();
		$opened    = false;
		$published = false;
		try {
			if ( true !== $archive->open( $archive_path, \ZipArchive::RDONLY ) ) {
				throw new \InvalidArgumentException( 'The portable source ZIP could not be opened.' );
			}
			$opened    = true;
			$entries   = $this->inspect_entries( $archive );
			$config    = $this->read_archive_configuration( $archive, $entries );
			$validator = new PortableSourceValidator();
			$validator->validate_site_configuration( $config );
			$this->assert_supported_entries( $entries, $config );
			foreach ( $entries as $entry ) {
				$this->extract_entry( $archive, $entry, $staging );
			}
			if ( ! $archive->close() ) {
				$opened = false;
				throw new \RuntimeException( 'The portable source ZIP could not be closed after extraction.' );
			}
			$opened = false;
			( new PortableSourceReader() )->read( $staging );
			if ( file_exists( $destination ) || is_link( $destination ) || ! rename( $staging, $destination ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Publish a fully validated extracted tree atomically on the same filesystem.
				throw new \RuntimeException( 'The validated portable source could not be published.' );
			}
			$published = true;
		} finally {
			if ( $opened ) {
				$archive->close();
			}
			if ( ! $published ) {
				$this->remove_tree( $staging );
			}
		}
	}

	/**
	 * Validates every ZIP entry path, file type, count, and uncompressed size.
	 *
	 * @param \ZipArchive $archive Open source archive.
	 * @return list<array{name: string, directory: bool, size: int}> Validated entries.
	 * @throws \InvalidArgumentException When archive entries are unsafe or over configured limits.
	 */
	private function inspect_entries( \ZipArchive $archive ): array {
		$num_files = $archive->numFiles; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive exposes numFiles using the PHP extension's fixed property name.
		if ( $num_files < 1 || $num_files > self::MAX_ENTRIES ) {
			throw new \InvalidArgumentException( 'The portable source ZIP has an unsupported number of entries.' );
		}

		$entries     = array();
		$seen_paths  = array();
		$total_bytes = 0;
		for ( $index = 0; $index < $num_files; ++$index ) {
			$name = $archive->getNameIndex( $index );
			if ( ! is_string( $name ) ) {
				throw new \InvalidArgumentException( 'The portable source ZIP contains an invalid entry name.' );
			}
			$is_directory = str_ends_with( $name, '/' );
			$normalized   = $is_directory ? substr( $name, 0, -1 ) : $name;
			$this->assert_safe_archive_path( $normalized );
			$path_key = strtolower( $normalized );
			if ( isset( $seen_paths[ $path_key ] ) ) {
				throw new \InvalidArgumentException( 'The portable source ZIP contains duplicate paths.' );
			}
			$seen_paths[ $path_key ] = true;

			$opsys      = 0;
			$attributes = 0;
			if ( $archive->getExternalAttributesIndex( $index, $opsys, $attributes ) && \ZipArchive::OPSYS_UNIX === $opsys ) {
				$type = ( $attributes >> 16 ) & 0170000;
				if ( in_array( $type, array( 0120000, 0010000, 0020000, 0060000, 0140000 ), true ) ) {
					throw new \InvalidArgumentException( 'The portable source ZIP contains a symlink or special file.' );
				}
				if ( ( $is_directory && 0040000 !== $type ) || ( ! $is_directory && 0 !== $type && 0100000 !== $type ) ) {
					throw new \InvalidArgumentException( 'A portable source ZIP entry has inconsistent file-type metadata.' );
				}
			}

			$stat = $archive->statIndex( $index );
			if ( ! is_array( $stat ) ) {
				throw new \InvalidArgumentException( 'The portable source ZIP contains an unreadable entry.' );
			}
			$size = $is_directory ? 0 : (int) ( $stat['size'] ?? -1 );
			if ( $size < 0 || $size > self::MAX_ENTRY_BYTES ) {
				throw new \InvalidArgumentException( 'A portable source ZIP entry exceeds the per-file size limit.' );
			}
			$total_bytes += $size;
			if ( $total_bytes > self::MAX_ARCHIVE_BYTES ) {
				throw new \InvalidArgumentException( 'The portable source ZIP exceeds the total uncompressed size limit.' );
			}
			$entries[] = array(
				'name'      => $normalized,
				'directory' => $is_directory,
				'size'      => $size,
			);
		}

		return $entries;
	}

	/**
	 * Reads and validates the one site configuration entry before extraction.
	 *
	 * @param \ZipArchive                                           $archive Open source archive.
	 * @param list<array{name: string, directory: bool, size: int}> $entries Checked entry list.
	 * @return array<string, mixed> Decoded site configuration.
	 * @throws \InvalidArgumentException When configuration is absent or malformed.
	 */
	private function read_archive_configuration( \ZipArchive $archive, array $entries ): array {
		$config_entries = array_filter(
			$entries,
			static fn( array $entry ): bool => '.staticberg/site.json' === $entry['name'] && ! $entry['directory']
		);
		if ( 1 !== count( $config_entries ) ) {
			throw new \InvalidArgumentException( 'The portable source ZIP must contain exactly one .staticberg/site.json file.' );
		}
		$config = $archive->getFromName( '.staticberg/site.json' );
		if ( ! is_string( $config ) ) {
			throw new \InvalidArgumentException( 'The portable site configuration could not be read from the ZIP.' );
		}
		try {
			$decoded = json_decode( $config, true, 512, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $exception ) {
			throw new \InvalidArgumentException( 'The portable site configuration in the ZIP is not valid JSON.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the JSON failure internally; archive diagnostics escape messages at presentation boundaries.
		}
		if ( ! is_array( $decoded ) ) {
			throw new \InvalidArgumentException( 'The portable site configuration in the ZIP must be a JSON object.' );
		}

		return $decoded;
	}

	/**
	 * Allows only the current source-format files and the configured local theme tree.
	 *
	 * @param list<array{name: string, directory: bool, size: int}> $entries Checked archive entries.
	 * @param array<string, mixed>                                  $configuration Validated site configuration.
	 * @throws \InvalidArgumentException When an entry is outside the supported format.
	 */
	private function assert_supported_entries( array $entries, array $configuration ): void {
		$theme_path = $configuration['theme']['path'] ?? '';
		foreach ( $entries as $entry ) {
			$name = $entry['name'];
			if ( in_array( $name, array( '.staticberg/site.json', '.staticberg/taxonomies.json', '.staticberg/dependencies.lock.json', '.staticberg/patterns.json', '.staticberg/theme.json', '.staticberg/navigation.json' ), true ) || ( ! $entry['directory'] && str_starts_with( $name, 'public/' ) ) ) {
				continue;
			}
			// Metadata templates and parts are limited to safe, direct-child HTML documents.
			if ( ! $entry['directory'] && preg_match( '#^\.staticberg/(?:templates|parts)/[a-z0-9][a-z0-9_-]*\.html$#', $name ) ) {
				continue;
			}
			// Content entries must be one HTML document directly under posts/ or pages/.
			if ( ! $entry['directory'] && preg_match( '#^content/(?:posts|pages)/[^/]+\.html$#', $name ) ) {
				continue;
			}
			if ( '' !== $theme_path && str_starts_with( $name, $theme_path . '/' ) ) {
				continue;
			}
			if ( $entry['directory'] && $this->is_parent_directory_of_supported_path( $name, $theme_path ) ) {
				continue;
			}
			throw new \InvalidArgumentException( 'The portable source ZIP contains an unsupported path.' );
		}
	}

	/**
	 * Checks whether a directory entry is an ancestor of an allowed file tree.
	 *
	 * @param string $directory ZIP directory path without trailing slash.
	 * @param string $theme_path Configured local theme path, or empty when not used.
	 * @return bool Whether the directory is needed for supported source entries.
	 */
	private function is_parent_directory_of_supported_path( string $directory, string $theme_path ): bool {
		$prefixes = array( '.staticberg', '.staticberg/templates', '.staticberg/parts', 'content', 'content/posts', 'content/pages', 'public' );
		if ( '' !== $theme_path ) {
			$segments = explode( '/', $theme_path );
			foreach ( $segments as $index => $segment ) {
				$prefixes[] = implode( '/', array_slice( $segments, 0, $index + 1 ) );
			}
		}

		return in_array( $directory, $prefixes, true );
	}

	/**
	 * Extracts one already-validated file or directory into private staging.
	 *
	 * @param \ZipArchive                                     $archive Open source archive.
	 * @param array{name: string, directory: bool, size: int} $entry Checked archive entry.
	 * @param string                                          $staging Private extraction root.
	 * @throws \InvalidArgumentException When entry bytes do not match the declared size.
	 * @throws \RuntimeException When an entry cannot be created or copied.
	 */
	private function extract_entry( \ZipArchive $archive, array $entry, string $staging ): void {
		$path = $staging . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $entry['name'] );
		if ( $entry['directory'] ) {
			if ( ! is_dir( $path ) && ! mkdir( $path, 0755, true ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create sanitized archive directories beneath private staging.
				throw new \RuntimeException( 'A source archive directory could not be created.' );
			}
			return;
		}

		$parent = dirname( $path );
		if ( ! is_dir( $parent ) && ! mkdir( $parent, 0755, true ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create parents for sanitized archive paths beneath private staging.
			throw new \RuntimeException( 'A source archive parent directory could not be created.' );
		}
		$input = $archive->getStream( $entry['name'] );
		if ( false === $input ) {
			throw new \InvalidArgumentException( 'A portable source ZIP entry could not be opened.' );
		}
		$output = fopen( $path, 'xb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Create a new file beneath the private extraction tree without overwriting entries.
		if ( false === $output ) {
			fclose( $input ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the ZIP entry stream when staging-file creation fails.
			throw new \RuntimeException( 'A portable source file could not be created.' );
		}
		$copied = stream_copy_to_stream( $input, $output, $entry['size'] + 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_stream_copy_to_stream -- Copy a bounded ZIP entry stream into the private extraction tree.
		fclose( $input ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the bounded ZIP entry stream after extraction.
		fclose( $output ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the staging file stream after extraction.
		if ( false === $copied || $copied !== $entry['size'] ) {
			unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove the incomplete file created by this extraction attempt.
			throw new \InvalidArgumentException( 'A portable source ZIP entry has inconsistent size metadata.' );
		}
	}

	/**
	 * Rejects absolute, drive-prefixed, backslash, and traversing ZIP paths.
	 *
	 * @param string $path ZIP entry path without a trailing directory slash.
	 * @throws \InvalidArgumentException When the ZIP path is unsafe.
	 */
	private function assert_safe_archive_path( string $path ): void {
		// Drive prefixes and control bytes are rejected before checking traversal segments.
		if ( '' === $path || str_starts_with( $path, '/' ) || preg_match( '/^[A-Za-z]:/', $path ) || str_contains( $path, '\\' ) || preg_match( '/[\x00-\x1F\x7F]/', $path ) ) {
			throw new \InvalidArgumentException( 'The portable source ZIP contains an unsafe path.' );
		}
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				throw new \InvalidArgumentException( 'The portable source ZIP path contains an unsafe segment.' );
			}
		}
	}

	/**
	 * Removes a private temporary source tree after archive operations.
	 *
	 * @param string $path Private directory created by this archive service.
	 */
	private function remove_tree( string $path ): void {
		if ( ! is_dir( $path ) || is_link( $path ) ) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $entry ) {
			if ( $entry->isDir() && ! $entry->isLink() ) {
				rmdir( $entry->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove private temporary archive-workspace directories.
			} else {
				unlink( $entry->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove files only from this private archive workspace.
			}
		}
		rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove this archive operation's private temporary root.
	}
}
