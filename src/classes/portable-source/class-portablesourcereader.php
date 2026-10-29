<?php
/**
 * Reads and validates portable source content collections from a directory.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

/**
 * Provides a deterministic, fully validated source snapshot for the importer.
 */
final class PortableSourceReader {
	/**
	 * Validates a source tree and returns its configuration and portable content records.
	 *
	 * @param string $source_directory Directory containing `.staticberg/site.json`.
	 * @return array<string, mixed> Validated source snapshot with optional entities, dependencies, and theme customizations.
	 * @throws \InvalidArgumentException When source files are malformed, unsafe, or ambiguous.
	 */
	public function read( string $source_directory ): array {
		$validator = new PortableSourceValidator();
		$config    = $validator->validate_directory( $source_directory );
		$root      = realpath( $source_directory );
		if ( false === $root ) {
			throw new \InvalidArgumentException( 'The portable source directory does not exist.' );
		}

		$this->validate_content_root( $root );
		$this->validate_public_root( $root );
		$this->validate_metadata_root( $root );
		$seen_ids       = array();
		$source         = array(
			'configuration' => $config,
			'posts'         => $this->read_collection( $root, 'posts', $seen_ids ),
			'pages'         => $this->read_collection( $root, 'pages', $seen_ids ),
		);
		$customizations = ( new PortableThemeCustomizations() )->read( $root );
		if ( null !== $customizations ) {
			$source['themeCustomizations'] = $customizations;
		}
		$patterns_path = $root . DIRECTORY_SEPARATOR . '.staticberg' . DIRECTORY_SEPARATOR . 'patterns.json';
		if ( file_exists( $patterns_path ) || is_link( $patterns_path ) ) {
			if ( is_link( $patterns_path ) || ! is_file( $patterns_path ) || ! is_readable( $patterns_path ) ) {
				throw new \InvalidArgumentException( '.staticberg/patterns.json must be a readable regular file without symlinks.' );
			}
			$patterns_json = file_get_contents( $patterns_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local portable pattern metadata.
			try {
				$patterns = json_decode( (string) $patterns_json, true, 512, JSON_THROW_ON_ERROR );
			} catch ( \JsonException $exception ) {
				throw new \InvalidArgumentException( '.staticberg/patterns.json is not valid JSON.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve parser details internally.
			}
			if ( ! is_array( $patterns ) ) {
				throw new \InvalidArgumentException( '.staticberg/patterns.json must contain a JSON object.' );
			}
			$source['patterns'] = ( new PortablePatternDocument() )->validate( $patterns );
		}
		$entities        = array(
			'formatVersion' => 1,
			'categories'    => array(),
			'tags'          => array(),
			'media'         => array(),
		);
		$taxonomies_path = $root . DIRECTORY_SEPARATOR . '.staticberg' . DIRECTORY_SEPARATOR . 'taxonomies.json';
		if ( file_exists( $taxonomies_path ) || is_link( $taxonomies_path ) ) {
			if ( is_link( $taxonomies_path ) || ! is_file( $taxonomies_path ) || ! is_readable( $taxonomies_path ) ) {
				throw new \InvalidArgumentException( '.staticberg/taxonomies.json must be a readable regular file without symlinks.' );
			}
			$entities_json = file_get_contents( $taxonomies_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the local taxonomy manifest, not a remote URL.
			if ( false === $entities_json ) {
				throw new \InvalidArgumentException( 'The portable taxonomy manifest could not be read.' );
			}
			try {
				$entities = json_decode( $entities_json, true, 512, JSON_THROW_ON_ERROR );
			} catch ( \JsonException $exception ) {
				throw new \InvalidArgumentException( 'The portable taxonomy manifest is not valid JSON.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve parser details internally; source diagnostics escape messages at presentation boundaries.
			}
			if ( ! is_array( $entities ) ) {
				throw new \InvalidArgumentException( 'The portable taxonomy manifest must be a JSON object.' );
			}
			$entities = ( new PortableEntityDocument() )->validate( $entities, false );
		}
		$entities['media'] = $this->read_media_sidecars( $root );
		if ( array() !== $entities['categories'] || array() !== $entities['tags'] || array() !== $entities['media'] ) {
			$source['entities'] = ( new PortableEntityDocument() )->validate( $entities );
		}
		$lock_path = $root . DIRECTORY_SEPARATOR . '.staticberg' . DIRECTORY_SEPARATOR . 'dependencies.lock.json';
		if ( file_exists( $lock_path ) || is_link( $lock_path ) ) {
			if ( is_link( $lock_path ) || ! is_file( $lock_path ) || ! is_readable( $lock_path ) ) {
				throw new \InvalidArgumentException( '.staticberg/dependencies.lock.json must be a readable regular file without symlinks.' );
			}
			$lock_json = file_get_contents( $lock_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the local dependency lock, not a remote URL.
			if ( false === $lock_json ) {
				throw new \InvalidArgumentException( 'The portable dependency lock could not be read.' );
			}
			try {
				$lock = json_decode( $lock_json, true, 512, JSON_THROW_ON_ERROR );
			} catch ( \JsonException $exception ) {
				throw new \InvalidArgumentException( 'The portable dependency lock is not valid JSON.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve parser detail internally; diagnostics display the safe wrapper message.
			}
			if ( ! is_array( $lock ) ) {
				throw new \InvalidArgumentException( 'The portable dependency lock must be a JSON object.' );
			}
			$source['dependencies'] = ( new PortableDependencyLock() )->validate( $lock );
		}
		$this->validate_entity_references( $root, $source );

		return $source;
	}

	/**
	 * Rejects dangling frontmatter term IDs instead of preserving unresolved references.
	 *
	 * @param string               $source_root Canonical source directory.
	 * @param array<string, mixed> $source Parsed source snapshot.
	 * @throws \InvalidArgumentException When a content term reference has no shared entity.
	 */
	private function validate_entity_references( string $source_root, array $source ): void {
		$term_ids = array();
		foreach ( array( 'categories', 'tags' ) as $collection ) {
			foreach ( $source['entities'][ $collection ] ?? array() as $entity ) {
				$term_ids[ $entity['id'] ] = true;
			}
		}
		$media_ids = array();
		foreach ( $source['entities']['media'] ?? array() as $media ) {
			$media_ids[ $media['id'] ] = true;
			$media_path                = $source_root . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $media['path'] );
			$real_path                 = realpath( $media_path );
			$public_root               = realpath( $source_root . DIRECTORY_SEPARATOR . 'public' );
			if ( false === $public_root || false === $real_path || ! is_file( $real_path ) || ! str_starts_with( $real_path, rtrim( $public_root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR ) ) {
				throw new \InvalidArgumentException( sprintf( 'Portable media file "%s" is missing or escapes public/.', $media['path'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The path is validated source metadata and diagnostic adapters escape output.
			}
		}
		$pattern_ids = array();
		foreach ( $source['patterns']['patterns'] ?? array() as $pattern ) {
			$pattern_ids[ $pattern['id'] ] = true;
		}
		foreach ( array( 'logoMediaId', 'iconMediaId' ) as $field ) {
			$identity_media_id = $source['configuration']['site'][ $field ] ?? null;
			if ( null !== $identity_media_id && ! isset( $media_ids[ $identity_media_id ] ) ) {
				throw new \InvalidArgumentException( sprintf( 'site.%s references a media ID with no public sidecar.', $field ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Site field name comes from a fixed allowlist.
			}
		}
		foreach ( array( 'posts', 'pages' ) as $collection ) {
			foreach ( $source[ $collection ] as $record ) {
				foreach ( $record['metadata']['termIds'] ?? array() as $term_id ) {
					if ( ! isset( $term_ids[ $term_id ] ) ) {
						throw new \InvalidArgumentException( sprintf( 'Content "%s" references a term ID that is missing from taxonomies.json.', $record['metadata']['slug'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Slug is validated source data and diagnostic adapters escape output.
					}
				}
				$featured_media_id = $record['metadata']['featuredMediaId'] ?? null;
				if ( null !== $featured_media_id && ! isset( $media_ids[ $featured_media_id ] ) ) {
					throw new \InvalidArgumentException( sprintf( 'Content "%s" references featured media with no public sidecar.', $record['metadata']['slug'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Slug is validated source data; diagnostic adapters escape output.
				}
				$this->assert_pattern_references( $record['content'], $pattern_ids );
			}
		}
		foreach ( array( 'templates', 'parts' ) as $collection ) {
			foreach ( $source['themeCustomizations'][ $collection ] ?? array() as $markup ) {
				$this->assert_pattern_references( $markup, $pattern_ids );
			}
		}
		foreach ( $source['themeCustomizations']['navigation']['menus'] ?? array() as $menu ) {
			$this->assert_pattern_references( $menu['content'], $pattern_ids );
		}
	}

	/**
	 * Discovers and validates media metadata sidecars under public/.
	 *
	 * @param string $source_root Canonical portable source root.
	 * @return list<array<string, string>> Media records with paths inferred from sidecar filenames.
	 * @throws \InvalidArgumentException When a sidecar is invalid or has no corresponding asset.
	 */
	private function read_media_sidecars( string $source_root ): array {
		$public_root = realpath( $source_root . DIRECTORY_SEPARATOR . 'public' );
		if ( false === $public_root ) {
			return array();
		}
		$prefix  = rtrim( $public_root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR;
		$records = array();
		try {
			$entries = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $public_root, \FilesystemIterator::SKIP_DOTS )
			);
			foreach ( $entries as $entry ) {
				if ( ! $entry->isFile() || ! str_ends_with( $entry->getFilename(), PortableMediaSidecar::SUFFIX ) ) {
					continue;
				}
				$sidecar_path = $entry->getRealPath();
				if ( false === $sidecar_path || ! str_starts_with( $sidecar_path, $prefix ) || ! is_readable( $sidecar_path ) ) {
					throw new \InvalidArgumentException( 'A portable media sidecar escapes public/ or cannot be read.' );
				}
				$sidecar_relative = substr( $sidecar_path, strlen( $prefix ) );
				$media_relative   = substr( $sidecar_relative, 0, -strlen( PortableMediaSidecar::SUFFIX ) );
				$media_path       = $public_root . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $media_relative );
				if ( '' === $media_relative || str_ends_with( $media_relative, PortableMediaSidecar::SUFFIX ) || is_link( $media_path ) || ! is_file( $media_path ) || false === realpath( $media_path ) ) {
					throw new \InvalidArgumentException( sprintf( 'Portable media sidecar "%s" has no regular media file beside it.', $sidecar_relative ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Relative paths are sourced from the validated public tree.
				}
				$json = file_get_contents( $sidecar_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a local metadata sidecar, not a remote URL.
				if ( false === $json ) {
					throw new \InvalidArgumentException( 'A portable media sidecar could not be read.' );
				}
				$records[] = ( new PortableMediaSidecar() )->parse( $json, $media_relative );
			}
		} catch ( \UnexpectedValueException $exception ) {
			throw new \InvalidArgumentException( 'The public media sidecars could not be enumerated.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve filesystem detail internally; diagnostics display a safe message.
		}
		return $records;
	}

	/**
	 * Rejects unsupported metadata files so source reading never silently drops them.
	 *
	 * @param string $source_root Canonical portable source root.
	 * @throws \InvalidArgumentException When unimplemented metadata is present.
	 */
	private function validate_metadata_root( string $source_root ): void {
		$metadata_directory = $source_root . DIRECTORY_SEPARATOR . '.staticberg';
		try {
			foreach ( new \DirectoryIterator( $metadata_directory ) as $entry ) {
				if ( $entry->isDot() || in_array( $entry->getFilename(), array( 'site.json', 'taxonomies.json', 'dependencies.lock.json', 'patterns.json', 'theme.json', 'navigation.json', 'templates', 'parts' ), true ) ) {
					continue;
				}
				throw new \InvalidArgumentException( 'The source contains unsupported .staticberg metadata.' );
			}
		} catch ( \UnexpectedValueException $exception ) {
			throw new \InvalidArgumentException( 'The .staticberg directory could not be enumerated.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve filesystem failure internally; source diagnostics escape messages at presentation boundaries.
		}
	}

	/**
	 * Rejects pattern references that do not resolve within patterns.json.
	 *
	 * @param string              $markup Portable block markup.
	 * @param array<string, bool> $pattern_ids Known portable pattern IDs.
	 * @throws \InvalidArgumentException When a synced pattern reference is dangling.
	 */
	private function assert_pattern_references( string $markup, array $pattern_ids ): void {
		// Parse serialized block comment attributes to catch database-local numeric pattern refs.
		if ( preg_match_all( '/<!--\s+wp:block\s+(.*?)\s*\/?>/s', $markup, $comments ) ) {
			foreach ( $comments[1] as $attributes_json ) {
				$attributes = json_decode( trim( $attributes_json ), true );
				if ( is_array( $attributes ) && isset( $attributes['ref'] ) && ! is_string( $attributes['ref'] ) ) {
					throw new \InvalidArgumentException( 'Source core/block references must use portable pattern UUID tokens, not WordPress database IDs.' );
				}
			}
		}
		// Stable pattern tokens found in markup must exist in patterns.json.
		preg_match_all( '/staticberg-pattern:\/\/([0-9a-f-]{36})/i', $markup, $matches );
		foreach ( $matches[1] as $pattern_id ) {
			if ( ! isset( $pattern_ids[ $pattern_id ] ) ) {
				throw new \InvalidArgumentException( 'A content record references a pattern ID missing from patterns.json.' );
			}
		}
	}

	/**
	 * Rejects unrecognized content collections instead of silently ignoring source records.
	 *
	 * @param string $source_root Canonical portable source root.
	 * @throws \InvalidArgumentException When the content root is unsafe or contains unknown collections.
	 */
	private function validate_content_root( string $source_root ): void {
		$content_directory = $source_root . DIRECTORY_SEPARATOR . 'content';
		if ( ! file_exists( $content_directory ) && ! is_link( $content_directory ) ) {
			return;
		}
		if ( is_link( $content_directory ) || ! is_dir( $content_directory ) || ! is_readable( $content_directory ) ) {
			throw new \InvalidArgumentException( 'content must be a readable directory without symlinks.' );
		}

		try {
			foreach ( new \DirectoryIterator( $content_directory ) as $entry ) {
				if ( $entry->isDot() ) {
					continue;
				}
				if ( $entry->isLink() || ! $entry->isDir() || ! in_array( $entry->getFilename(), array( 'posts', 'pages' ), true ) ) {
					throw new \InvalidArgumentException( 'The content directory may contain only posts/ and pages/ collections.' );
				}
			}
		} catch ( \UnexpectedValueException $exception ) {
			throw new \InvalidArgumentException( 'The content directory could not be enumerated.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve filesystem failure internally; source diagnostics escape messages at presentation boundaries.
		}
	}

	/**
	 * Validates all public assets and refuses links or special files.
	 *
	 * @param string $source_root Canonical portable source root.
	 * @throws \InvalidArgumentException When public paths contain links or special files.
	 */
	private function validate_public_root( string $source_root ): void {
		$public_directory = $source_root . DIRECTORY_SEPARATOR . 'public';
		if ( ! file_exists( $public_directory ) && ! is_link( $public_directory ) ) {
			return;
		}
		if ( is_link( $public_directory ) || ! is_dir( $public_directory ) || ! is_readable( $public_directory ) ) {
			throw new \InvalidArgumentException( 'public must be a readable directory without symlinks.' );
		}
		try {
			$entries = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $public_directory, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::SELF_FIRST
			);
			foreach ( $entries as $entry ) {
				if ( $entry->isLink() || ( ! $entry->isDir() && ! $entry->isFile() ) ) {
					throw new \InvalidArgumentException( 'The public directory cannot contain symlinks or special files.' );
				}
			}
		} catch ( \UnexpectedValueException $exception ) {
			throw new \InvalidArgumentException( 'The public directory could not be enumerated.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve filesystem failure internally; source diagnostics escape messages at presentation boundaries.
		}
	}

	/**
	 * Reads a collection in filename order and rejects path or identity conflicts.
	 *
	 * @param string              $source_root Canonical portable source root.
	 * @param string              $collection  Supported content collection name.
	 * @param array<string, true> $seen_ids Portable IDs already seen in this source snapshot.
	 * @return list<array{metadata: array<string, mixed>, content: string}> Collection records.
	 * @throws \InvalidArgumentException When a collection entry is invalid or duplicated.
	 */
	private function read_collection( string $source_root, string $collection, array &$seen_ids ): array {
		$content_directory = $source_root . DIRECTORY_SEPARATOR . 'content';
		$directory         = $content_directory . DIRECTORY_SEPARATOR . $collection;
		if ( ! file_exists( $directory ) && ! is_link( $directory ) ) {
			return array();
		}
		if ( is_link( $directory ) || ! is_dir( $directory ) || ! is_readable( $directory ) ) {
			throw new \InvalidArgumentException( 'A content collection must be a readable directory without symlinks.' );
		}

		$documents = array();
		$parser    = new PortableContentDocument();
		$prefix    = rtrim( $directory, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR;
		try {
			$entries = new \DirectoryIterator( $directory );
			foreach ( $entries as $entry ) {
				if ( $entry->isDot() ) {
					continue;
				}
				if ( $entry->isLink() || ! $entry->isFile() || 'html' !== $entry->getExtension() ) {
					throw new \InvalidArgumentException( sprintf( 'content/%s may contain only regular .html documents.', $collection ) );
				}

				$path = $entry->getRealPath();
				if ( false === $path || ! str_starts_with( $path, $prefix ) || ! is_readable( $path ) ) {
					throw new \InvalidArgumentException( sprintf( 'A content file escapes or cannot be read from content/%s.', $collection ) );
				}

				$document = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a local portable source document, not a remote URL.
				if ( false === $document ) {
					throw new \InvalidArgumentException( sprintf( 'A content document in content/%s could not be read.', $collection ) );
				}
				try {
					$record = $parser->parse( $document, pathinfo( $entry->getFilename(), PATHINFO_FILENAME ) );
				} catch ( \InvalidArgumentException $exception ) {
					throw new \InvalidArgumentException( sprintf( 'Invalid content document "content/%s/%s".', $collection, $entry->getFilename() ), 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve parser detail internally; source diagnostics escape messages at presentation boundaries.
				}

				$portable_id = $record['metadata']['id'];
				if ( isset( $seen_ids[ $portable_id ] ) ) {
					throw new \InvalidArgumentException( sprintf( 'Portable content ID "%s" is duplicated.', $portable_id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- UUID syntax is validated; diagnostic presentation escapes displayed text.
				}
				$seen_ids[ $portable_id ] = true;
				$documents[]              = $record;
			}
		} catch ( \UnexpectedValueException $exception ) {
			throw new \InvalidArgumentException( sprintf( 'content/%s could not be enumerated.', $collection ), 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve filesystem failure internally; the diagnostic presentation escapes displayed text.
		}

		usort(
			$documents,
			static function ( array $left, array $right ): int {
				return strcmp( $left['metadata']['slug'], $right['metadata']['slug'] );
			}
		);

		return $documents;
	}
}
