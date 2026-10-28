<?php
/**
 * Writes complete portable source snapshots to new directories.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

/**
 * Stages source files privately and publishes the completed directory atomically.
 */
final class PortableSourceWriter {
	/**
	 * Writes a validated source snapshot to a destination that does not exist.
	 *
	 * @param string                $destination           New source directory path.
	 * @param array<string, mixed>  $source                Validated portable source snapshot.
	 * @param string|null           $local_theme_directory Directory containing the source-local theme, when configured.
	 * @param string|null           $public_directory Directory containing the source's public assets.
	 * @param array<string, string> $public_overrides Safe public-relative paths mapped to local override files.
	 * @throws \InvalidArgumentException When source data, destination, or local theme is invalid.
	 * @throws \RuntimeException When staging or publishing fails.
	 */
	public function write( string $destination, array $source, ?string $local_theme_directory = null, ?string $public_directory = null, array $public_overrides = array() ): void {
		$this->assert_snapshot( $source );
		$validator = new PortableSourceValidator();
		$validator->validate_site_configuration( $source['configuration'] );

		$has_local_theme = isset( $source['configuration']['theme']['path'] );
		if ( $has_local_theme && null === $local_theme_directory ) {
			throw new \InvalidArgumentException( 'A local theme directory must be provided when theme.path is configured.' );
		}
		if ( ! $has_local_theme && null !== $local_theme_directory ) {
			throw new \InvalidArgumentException( 'A local theme directory must be provided exactly when theme.path is configured.' );
		}
		$has_media = isset( $source['entities']['media'] ) && array() !== $source['entities']['media'];
		if ( $has_media && null === $public_directory ) {
			throw new \InvalidArgumentException( 'A public asset directory is required when portable media is configured.' );
		}
		if ( ! $has_media && null !== $public_directory && ! is_dir( $public_directory ) ) {
			throw new \InvalidArgumentException( 'The public asset directory does not exist.' );
		}
		if ( file_exists( $destination ) || is_link( $destination ) || '' === basename( $destination ) ) {
			throw new \InvalidArgumentException( 'The portable source destination must be a new directory.' );
		}
		$parent = realpath( dirname( $destination ) );
		if ( false === $parent || ! is_dir( $parent ) || ! is_writable( $parent ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Preflight a local output parent before creating the private staging directory.
			throw new \InvalidArgumentException( 'The parent of the portable source destination must be writable.' );
		}

		$destination = $parent . DIRECTORY_SEPARATOR . basename( $destination );
		$staging     = $parent . DIRECTORY_SEPARATOR . '.staticberg-source-' . bin2hex( random_bytes( 12 ) );
		if ( ! mkdir( $staging, 0700 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create a private staging directory beside the destination for atomic publication.
			throw new \RuntimeException( 'A private source staging directory could not be created.' );
		}

		$published = false;
		try {
			try {
				$config_json = json_encode( $source['configuration'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Serialize portable source JSON consistently in standalone tests and runtime.
			} catch ( \JsonException $exception ) {
				throw new \InvalidArgumentException( 'The portable site configuration cannot be encoded as JSON.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the encoding failure internally; the diagnostic presentation uses the safe wrapper message.
			}
			$this->write_file(
				$staging . DIRECTORY_SEPARATOR . '.staticberg' . DIRECTORY_SEPARATOR . 'site.json',
				$config_json
			);
			if ( isset( $source['entities'] ) ) {
				if ( array() !== ( $source['entities']['categories'] ?? array() ) || array() !== ( $source['entities']['tags'] ?? array() ) ) {
					$entities_json = ( new PortableEntityDocument() )->serialize( $source['entities'] );
					$this->write_file( $staging . DIRECTORY_SEPARATOR . '.staticberg' . DIRECTORY_SEPARATOR . 'taxonomies.json', $entities_json );
				}
			}
			if ( isset( $source['patterns'] ) ) {
				$patterns_json = ( new PortablePatternDocument() )->serialize( $source['patterns'] );
				$this->write_file( $staging . DIRECTORY_SEPARATOR . '.staticberg' . DIRECTORY_SEPARATOR . 'patterns.json', $patterns_json );
			}
			if ( isset( $source['dependencies'] ) ) {
				$lock_json = ( new PortableDependencyLock() )->serialize( $source['dependencies'] );
				$this->write_file( $staging . DIRECTORY_SEPARATOR . '.staticberg' . DIRECTORY_SEPARATOR . 'dependencies.lock.json', $lock_json );
			}
			if ( isset( $source['themeCustomizations'] ) ) {
				$customizations = ( new PortableThemeCustomizations() )->validate( $source['themeCustomizations'] );
				if ( isset( $customizations['globalStyles'] ) ) {
					$this->write_json_file( $staging . DIRECTORY_SEPARATOR . '.staticberg' . DIRECTORY_SEPARATOR . 'theme.json', $customizations['globalStyles'] );
				}
				if ( isset( $customizations['navigation'] ) ) {
					$this->write_json_file( $staging . DIRECTORY_SEPARATOR . '.staticberg' . DIRECTORY_SEPARATOR . 'navigation.json', $customizations['navigation'] );
				}
				foreach ( array( 'templates', 'parts' ) as $collection ) {
					foreach ( $customizations[ $collection ] ?? array() as $slug => $markup ) {
						$this->write_file( $staging . DIRECTORY_SEPARATOR . '.staticberg' . DIRECTORY_SEPARATOR . $collection . DIRECTORY_SEPARATOR . $slug . '.html', $markup );
					}
				}
			}
			$processor = new PortableContentDocument();
			foreach ( array( 'posts', 'pages' ) as $collection ) {
				foreach ( $source[ $collection ] as $record ) {
					$relative_path = 'content/' . $collection . '/' . $record['metadata']['slug'] . '.html';
					$this->write_file(
						$staging . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $relative_path ),
						$processor->serialize( $record['metadata'], $record['content'] )
					);
				}
			}

			if ( $has_local_theme ) {
				$this->copy_local_theme(
					(string) $local_theme_directory,
					$staging . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $source['configuration']['theme']['path'] )
				);
			}
			if ( null !== $public_directory && is_dir( $public_directory ) ) {
				$this->copy_public_directory( $public_directory, $staging . DIRECTORY_SEPARATOR . 'public' );
			}
			foreach ( $public_overrides as $relative_path => $override_path ) {
				$this->copy_public_override( $relative_path, $override_path, $staging . DIRECTORY_SEPARATOR . 'public' );
			}
			foreach ( $source['entities']['media'] ?? array() as $media ) {
				$sidecar_path = $staging . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $media['path'] . PortableMediaSidecar::SUFFIX );
				$this->write_file( $sidecar_path, ( new PortableMediaSidecar() )->serialize( $media ) );
			}

			( new PortableSourceReader() )->read( $staging );
			if ( file_exists( $destination ) || is_link( $destination ) || ! rename( $staging, $destination ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Publish the validated staging tree atomically on the same filesystem.
				throw new \RuntimeException( 'The completed portable source directory could not be published.' );
			}
			$published = true;
		} finally {
			if ( ! $published ) {
				$this->remove_tree( $staging );
			}
		}
	}

	/**
	 * Writes one validated exported media byte override into the staged public tree.
	 *
	 * @param string $relative_path Safe source-relative asset path.
	 * @param string $source_path Local WordPress attachment file.
	 * @param string $public_root Staged public directory.
	 * @throws \InvalidArgumentException When either path is unsafe.
	 * @throws \RuntimeException When the file cannot be copied.
	 */
	private function copy_public_override( string $relative_path, string $source_path, string $public_root ): void {
		( new PortableEntityDocument() )->validate(
			array(
				'formatVersion' => 1,
				'media'         => array(
					array(
						'id'   => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
						'path' => $relative_path,
					),
				),
			)
		);
		$real_source = realpath( $source_path );
		if ( false === $real_source || ! is_file( $real_source ) || is_link( $source_path ) ) {
			throw new \InvalidArgumentException( 'An exported WordPress attachment is missing or unsafe.' );
		}
		$target = $public_root . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $relative_path );
		$parent = dirname( $target );
		if ( ! is_dir( $parent ) && ! mkdir( $parent, 0755, true ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create a safe path under private staging.
			throw new \RuntimeException( 'An exported public media directory could not be created.' );
		}
		if ( ! copy( $real_source, $target ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- Copy validated local attachment bytes into private staging.
			throw new \RuntimeException( 'A local attachment could not be exported to portable public assets.' );
		}
	}

	/**
	 * Copies public source assets while refusing links and special files.
	 *
	 * @param string $source_directory Existing public directory.
	 * @param string $destination_directory Public directory beneath staging.
	 * @throws \InvalidArgumentException When the public tree contains unsafe entries.
	 * @throws \RuntimeException When a public asset cannot be copied.
	 */
	private function copy_public_directory( string $source_directory, string $destination_directory ): void {
		$source_root = realpath( $source_directory );
		if ( false === $source_root || ! is_dir( $source_root ) || is_link( $source_directory ) ) {
			throw new \InvalidArgumentException( 'The public asset directory is missing or is a symlink.' );
		}
		if ( ! mkdir( $destination_directory, 0755, true ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create public assets beneath the writer's private staging tree.
			throw new \RuntimeException( 'The public asset destination could not be created.' );
		}
		$prefix   = rtrim( $source_root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR;
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $source_root, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::SELF_FIRST
		);
		foreach ( $iterator as $entry ) {
			if ( $entry->isLink() || ( ! $entry->isDir() && ! $entry->isFile() ) ) {
				throw new \InvalidArgumentException( 'The public asset tree cannot contain symlinks or special files.' );
			}
			$source_path = $entry->getRealPath();
			if ( false === $source_path || ! str_starts_with( $source_path, $prefix ) ) {
				throw new \InvalidArgumentException( 'A public asset escapes its source directory.' );
			}
			$relative_path = substr( $source_path, strlen( $prefix ) );
			$target_path   = $destination_directory . DIRECTORY_SEPARATOR . $relative_path;
			if ( $entry->isDir() ) {
				if ( ! mkdir( $target_path, 0755, true ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Recreate safe public asset directories beneath private staging.
					throw new \RuntimeException( 'A public asset subdirectory could not be created.' );
				}
				continue;
			}
			if ( ! copy( $source_path, $target_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- Copy only user-selected local public source assets into staging.
				throw new \RuntimeException( 'A public asset file could not be copied.' );
			}
		}
	}

	/**
	 * Checks the top-level snapshot shape before files are created.
	 *
	 * @param array<string, mixed> $source Candidate source snapshot.
	 * @throws \InvalidArgumentException When required fields or collections have invalid types.
	 */
	private function assert_snapshot( array $source ): void {
		$keys = array_keys( $source );
		sort( $keys );
		$expected_keys = array( 'configuration', 'pages', 'posts' );
		if ( isset( $source['dependencies'] ) ) {
			$expected_keys[] = 'dependencies';
			sort( $expected_keys );
			if ( ! is_array( $source['dependencies'] ) ) {
				throw new \InvalidArgumentException( 'The dependency lock must be a structured object.' );
			}
			( new PortableDependencyLock() )->validate( $source['dependencies'] );
		}
		if ( isset( $source['themeCustomizations'] ) ) {
			$expected_keys[] = 'themeCustomizations';
			if ( ! is_array( $source['themeCustomizations'] ) ) {
				throw new \InvalidArgumentException( 'Portable theme customizations must be structured data.' );
			}
			( new PortableThemeCustomizations() )->validate( $source['themeCustomizations'] );
		}
		if ( isset( $source['entities'] ) ) {
			$expected_keys[] = 'entities';
			if ( ! is_array( $source['entities'] ) ) {
				throw new \InvalidArgumentException( 'Portable entities must be provided as a structured object.' );
			}
			( new PortableEntityDocument() )->validate( $source['entities'] );
		}
		if ( isset( $source['patterns'] ) ) {
			$expected_keys[] = 'patterns';
			if ( ! is_array( $source['patterns'] ) ) {
				throw new \InvalidArgumentException( 'Portable patterns must be provided as a structured object.' );
			}
			( new PortablePatternDocument() )->validate( $source['patterns'] );
		}
		sort( $expected_keys );
		if ( $expected_keys !== $keys || ! is_array( $source['configuration'] ) ) {
			throw new \InvalidArgumentException( 'A source snapshot must contain configuration, posts, and pages, with optional entities.' );
		}
		foreach ( array( 'posts', 'pages' ) as $collection ) {
			if ( ! is_array( $source[ $collection ] ) || ! array_is_list( $source[ $collection ] ) ) {
				throw new \InvalidArgumentException( 'Each source collection must be a list.' );
			}
		}

		$processor = new PortableContentDocument();
		$seen_ids  = array();
		foreach ( array( 'posts', 'pages' ) as $collection ) {
			$seen_slugs = array();
			foreach ( $source[ $collection ] as $record ) {
				if ( ! is_array( $record ) || array( 'content', 'metadata' ) !== $this->sorted_keys( $record ) || ! is_array( $record['metadata'] ) || ! is_string( $record['content'] ) ) {
					throw new \InvalidArgumentException( 'Each portable content record must contain metadata and content only.' );
				}
				$processor->serialize( $record['metadata'], $record['content'] );
				$portable_id = $record['metadata']['id'];
				$slug        = $record['metadata']['slug'];
				if ( isset( $seen_ids[ $portable_id ] ) || isset( $seen_slugs[ $slug ] ) ) {
					throw new \InvalidArgumentException( 'Portable content IDs and slugs must be unique within their source collection.' );
				}
				$seen_ids[ $portable_id ] = true;
				$seen_slugs[ $slug ]      = true;
			}
		}
	}

	/**
	 * Returns an array's keys in deterministic order for snapshot-shape checks.
	 *
	 * @param array<string, mixed> $value Array to inspect.
	 * @return string[] Sorted array keys.
	 */
	private function sorted_keys( array $value ): array {
		$keys = array_keys( $value );
		sort( $keys );
		return $keys;
	}

	/**
	 * Writes one file beneath the private staging directory, creating its parents as needed.
	 *
	 * @param string $path Destination file path beneath staging.
	 * @param string $contents File bytes.
	 * @throws \RuntimeException When a directory or file cannot be written.
	 */
	private function write_file( string $path, string $contents ): void {
		$directory = dirname( $path );
		if ( ! is_dir( $directory ) && ! mkdir( $directory, 0755, true ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create directories beneath the private staging tree without interactive filesystem credentials.
			throw new \RuntimeException( 'A portable source directory could not be created.' );
		}
		if ( false === file_put_contents( $path, $contents, LOCK_EX ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write generated source files into the private staging tree.
			throw new \RuntimeException( 'A portable source file could not be written.' );
		}
	}

	/**
	 * Writes deterministic JSON to a private staging path.
	 *
	 * @param string               $path Target file beneath staging.
	 * @param array<string, mixed> $value JSON object.
	 * @throws \InvalidArgumentException When JSON encoding fails.
	 */
	private function write_json_file( string $path, array $value ): void {
		try {
			$json = json_encode( $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n"; // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Keep portable source encoding independent of WordPress bootstrap.
		} catch ( \JsonException $exception ) {
			throw new \InvalidArgumentException( 'Portable theme customization JSON could not be encoded.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve encoder details internally; diagnostics display the safe wrapper.
		}
		$this->write_file( $path, $json );
	}

	/**
	 * Copies a theme directory while refusing links and special files.
	 *
	 * @param string $source_directory Existing local theme directory.
	 * @param string $destination_directory Theme destination beneath staging.
	 * @throws \InvalidArgumentException When the source theme is invalid or contains unsafe entries.
	 * @throws \RuntimeException When a theme file cannot be copied.
	 */
	private function copy_local_theme( string $source_directory, string $destination_directory ): void {
		$source_root = realpath( $source_directory );
		if ( false === $source_root || ! is_dir( $source_root ) || is_link( $source_directory ) ) {
			throw new \InvalidArgumentException( 'The source-local theme directory does not exist or is a symlink.' );
		}
		if ( ! mkdir( $destination_directory, 0755, true ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the theme directory inside private staging output.
			throw new \RuntimeException( 'The source-local theme destination could not be created.' );
		}

		$prefix   = rtrim( $source_root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR;
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $source_root, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::SELF_FIRST
		);
		foreach ( $iterator as $entry ) {
			if ( $entry->isLink() || ( ! $entry->isDir() && ! $entry->isFile() ) ) {
				throw new \InvalidArgumentException( 'The source-local theme cannot contain symlinks or special files.' );
			}
			$source_path = $entry->getRealPath();
			if ( false === $source_path || ! str_starts_with( $source_path, $prefix ) ) {
				throw new \InvalidArgumentException( 'The source-local theme contains an entry outside its directory.' );
			}
			$relative_path = substr( $source_path, strlen( $prefix ) );
			$target_path   = $destination_directory . DIRECTORY_SEPARATOR . $relative_path;
			$target_parent = dirname( $target_path );
			if ( $entry->isDir() ) {
				if ( ! is_dir( $target_path ) && ! mkdir( $target_path, 0755, true ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Recreate source theme directories beneath private staging output.
					throw new \RuntimeException( 'A source-local theme subdirectory could not be created.' );
				}
				continue;
			}
			if ( ! is_dir( $target_parent ) && ! mkdir( $target_parent, 0755, true ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create parents for copied theme files inside private staging output.
				throw new \RuntimeException( 'A source-local theme subdirectory could not be created.' );
			}
			if ( ! copy( $source_path, $target_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- Copy user-selected theme files into the portable source staging tree.
				throw new \RuntimeException( 'A source-local theme file could not be copied.' );
			}
		}
	}

	/**
	 * Removes an incomplete private staging directory after a failed write.
	 *
	 * @param string $path Private staging directory created by this writer.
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
				// This directory was created by the current writer operation inside its private staging path.
				rmdir( $entry->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove private temporary staging directories created by this writer.
			} else {
				unlink( $entry->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only files from this operation's private staging tree.
			}
		}
		// This root was created exclusively by the current writer operation.
		rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove this writer operation's private staging root.
	}
}
