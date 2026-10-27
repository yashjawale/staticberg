<?php
/**
 * Exports the linked WordPress workspace into a new portable source directory.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

use Staticberg\Cli\CLI;

/**
 * Merges managed workspace edits into a validated source snapshot without destructive sync.
 */
final class PortableSourceExporter {
	/**
	 * Exports managed content into a new source directory without replacing existing files.
	 *
	 * @param string $source_directory Existing portable source checkout used as the base.
	 * @param string $destination New output directory.
	 * @return array{created: int, updated: int, unchanged: int} Export summary.
	 * @throws \InvalidArgumentException When source identity, paths, or edit baselines conflict.
	 */
	public function export( string $source_directory, string $destination ): array {
		$source  = ( new PortableSourceReader() )->read( $source_directory );
		$site_id = $source['configuration']['site']['id'];
		if ( get_option( 'staticberg_source_identity', '' ) !== $site_id ) {
			throw new \InvalidArgumentException( 'This WordPress workspace is not linked to the supplied portable source site.' );
		}
		$referenced_media_overrides = array();
		( new PortablePatternsSync() )->merge_export( $source );
		$this->include_pattern_media( $source, $referenced_media_overrides );
		$this->include_site_identity_media( $source, $referenced_media_overrides );
		( new PortableSiteSettingsSync() )->merge_export( $source['configuration'] );
		( new PortableSiteIdentityAssetsSync() )->merge_export( $source['configuration'] );

		$source_index = array(
			'post' => array(),
			'page' => array(),
		);
		foreach ( array(
			'posts' => 'post',
			'pages' => 'page',
		) as $collection => $post_type ) {
			foreach ( $source[ $collection ] as $record ) {
				$source_index[ $post_type ][ $record['metadata']['id'] ] = $record;
			}
		}

		$summary = array(
			'created'   => 0,
			'updated'   => 0,
			'unchanged' => 0,
		);
		foreach ( array(
			'post' => 'posts',
			'page' => 'pages',
		) as $post_type => $collection ) {
			foreach ( $this->published_posts( $post_type ) as $post ) {
				if ( '1' === get_post_meta( $post->ID, '_staticberg_source_excluded', true ) ) {
					continue;
				}
				$portable_id = get_post_meta( $post->ID, '_staticberg_source_id', true );
				if ( ! is_string( $portable_id ) || '' === $portable_id ) {
					continue; // Existing content is included only after explicit adoption.
				}
				( new PortableIdMapper() )->find_post_id( $portable_id );
				$this->include_assigned_terms( $post, $source );
				$this->include_referenced_media( $post, $source, $referenced_media_overrides );
				$source_record = $source_index[ $post_type ][ $portable_id ] ?? null;
				$local_record  = $this->record_from_post( $post, $portable_id, $source_record, array_keys( $source_index['page'] ) );
				if ( ! isset( $source_index[ $post_type ][ $portable_id ] ) ) {
					if ( '' !== get_post_meta( $post->ID, '_staticberg_source_baseline', true ) ) {
						throw new \InvalidArgumentException( sprintf( 'Managed content "%s" was removed from source; export will not re-add it automatically.', $post->post_name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WordPress slug is used only in a diagnostic; CLI output escapes it.
					}
					$source[ $collection ][] = $local_record;
					++$summary['created'];
					continue;
				}

				$baseline = get_post_meta( $post->ID, '_staticberg_source_baseline', true );
				if ( ! is_string( $baseline ) || '' === $baseline ) {
					throw new \InvalidArgumentException( sprintf( 'Adopted content "%s" already exists in source but has no safe comparison baseline.', $post->post_name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WordPress slug is used only in a diagnostic; CLI output escapes it.
				}
				$source_hash = $this->content_hash( $this->wordpress_data_from_record( $source_record ), $source_record['metadata']['termIds'] ?? array() );
				$local_terms = ( new PortableTermMapper() )->portable_ids_for_post( $post->ID );
				$local_hash  = $this->content_hash( $this->wordpress_data_from_post( $post ), $local_terms );
				if ( hash_equals( $baseline, $local_hash ) || hash_equals( $source_hash, $local_hash ) ) {
					++$summary['unchanged'];
					continue;
				}
				if ( ! hash_equals( $baseline, $source_hash ) ) {
					throw new \InvalidArgumentException( sprintf( 'Portable content "%s" has conflicting source and workspace edits.', $post->post_name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WordPress slug is used only in a diagnostic; CLI output escapes it.
				}

				$source[ $collection ] = $this->replace_record( $source[ $collection ], $local_record );
				++$summary['updated'];
			}
		}
		$this->merge_local_term_edits( $source );
		( new PortableThemeCustomizationsExporter() )->merge( $source );
		$design_asset_overrides = ( new PortableDesignAssetsSync() )->merge_export( $source, $source_directory );
		if ( isset( $source['themeCustomizations'] ) ) {
			$source['themeCustomizations'] = ( new PortablePatternReferences() )->customizations_to_portable( $source['themeCustomizations'] );
		}
		if ( isset( $source['themeCustomizations'] ) ) {
			$source['themeCustomizations'] = ( new PortableThemeCustomizations() )->validate( $source['themeCustomizations'] );
		}

		$local_theme      = isset( $source['configuration']['theme']['path'] )
			? rtrim( realpath( $source_directory ), DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $source['configuration']['theme']['path'] )
			: null;
		$public_directory = rtrim( realpath( $source_directory ), DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR . 'public';
		$public_overrides = array_merge( $this->merge_local_media_bytes( $source, $source_directory ), $referenced_media_overrides, $design_asset_overrides );
		( new PortableSourceWriter() )->write( $destination, $source, $local_theme, is_dir( $public_directory ) ? $public_directory : null, $public_overrides );
		return $summary;
	}

	/**
	 * Ensures media referenced only by source-linked patterns is included in the portable entity collection.
	 *
	 * @param array<string, mixed>  $source Portable source snapshot.
	 * @param array<string, string> $overrides Public-relative paths to local attachment files.
	 */
	private function include_pattern_media( array &$source, array &$overrides ): void {
		$pattern_ids = array_column( $source['patterns']['patterns'] ?? array(), 'id' );
		if ( array() === $pattern_ids ) {
			return;
		}
		$patterns = get_posts(
			array(
				'post_type'      => 'wp_block',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
			)
		);
		foreach ( $patterns as $pattern ) {
			$id = get_post_meta( $pattern->ID, '_staticberg_source_pattern_id', true );
			if ( is_string( $id ) && in_array( $id, $pattern_ids, true ) ) {
				$this->include_referenced_media( $pattern, $source, $overrides );
			}
		}
	}

	/**
	 * Adopts a selected logo/icon attachment into the portable media entities before export.
	 *
	 * @param array<string, mixed>  $source Portable source snapshot.
	 * @param array<string, string> $overrides Public-relative paths to local attachment files.
	 */
	private function include_site_identity_media( array &$source, array &$overrides ): void {
		foreach ( array( 'site_logo', 'site_icon' ) as $option ) {
			$attachment_id = (int) get_option( $option, 0 );
			$attachment    = get_post( $attachment_id );
			if ( 0 === $attachment_id || ! $attachment instanceof \WP_Post || 'attachment' !== $attachment->post_type ) {
				continue;
			}
			// Reuse attachment discovery with the identity asset URL as the reference markup.
			$reference = new \WP_Post(
				(object) array(
					'ID'           => 0,
					'post_content' => (string) wp_get_attachment_url( $attachment_id ),
				)
			);
			$this->include_referenced_media( $reference, $source, $overrides );
		}
	}

	/**
	 * Adds source identities for attachments referenced by linked content and exports their bytes.
	 *
	 * @param \WP_Post              $post Linked post or page being exported.
	 * @param array<string, mixed>  $source Portable snapshot updated with media entities.
	 * @param array<string, string> $overrides Public-relative path to local attachment path.
	 * @throws \InvalidArgumentException When a referenced attachment cannot be represented safely.
	 * @throws \RuntimeException When media identity or baseline metadata cannot be saved.
	 */
	private function include_referenced_media( \WP_Post $post, array &$source, array &$overrides ): void {
		$attachment_ids = get_posts(
			array(
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'posts_per_page'         => -1,
				'fields'                 => 'ids',
				'update_post_meta_cache' => true,
				'no_found_rows'          => true,
			)
		);
		$referenced     = array();
		$markup         = $post->post_content;
		$thumbnail      = (int) get_post_thumbnail_id( $post->ID );
		if ( 0 < $thumbnail ) {
			$referenced[ $thumbnail ] = true;
		}
		$media_references = new PortableMediaReferences();
		foreach ( $attachment_ids as $attachment_id ) {
			if ( $media_references->references_attachment( $markup, (int) $attachment_id ) ) {
				$referenced[ (int) $attachment_id ] = true;
			}
		}
		foreach ( array_keys( $referenced ) as $attachment_id ) {
			$file = get_attached_file( $attachment_id );
			if ( ! is_string( $file ) || ! is_file( $file ) || is_link( $file ) ) {
				throw new \InvalidArgumentException( 'A referenced WordPress attachment is missing or unsafe.' );
			}
			$portable_id = get_post_meta( $attachment_id, '_staticberg_source_media_id', true );
			if ( ! is_string( $portable_id ) || ! wp_is_uuid( $portable_id, 4 ) ) {
				$portable_id = wp_generate_uuid4();
				update_post_meta( $attachment_id, '_staticberg_source_media_id', $portable_id );
			}
			$path = get_post_meta( $attachment_id, '_staticberg_source_media_path', true );
			if ( ! is_string( $path ) || '' === $path ) {
				$extension = strtolower( (string) pathinfo( $file, PATHINFO_EXTENSION ) );
				if ( '' !== $extension && ! preg_match( '/^[a-z0-9]{1,10}$/', $extension ) ) {
					throw new \InvalidArgumentException( 'A referenced attachment has an unsafe file extension.' );
				}
				$path = 'media/' . $portable_id . ( '' !== $extension ? '.' . $extension : '' );
				update_post_meta( $attachment_id, '_staticberg_source_media_path', $path );
			}
			$hash = hash_file( 'sha256', $file );
			if ( ! is_string( $hash ) ) {
				throw new \RuntimeException( 'A referenced attachment could not be fingerprinted.' );
			}
			$baseline = get_post_meta( $attachment_id, '_staticberg_source_media_baseline', true );
			if ( ! is_string( $baseline ) || '' === $baseline ) {
				update_post_meta( $attachment_id, '_staticberg_source_media_baseline', $hash );
			}
			$media_records = $source['entities']['media'] ?? array();
			$known         = false;
			foreach ( $media_records as $record ) {
				if ( $portable_id === $record['id'] ) {
					$known = true;
					break;
				}
			}
			if ( ! $known ) {
				if ( ! isset( $source['entities'] ) ) {
					$source['entities'] = array(
						'formatVersion' => 1,
						'categories'    => array(),
						'tags'          => array(),
						'media'         => array(),
					);
				}
				$source['entities']['media'][] = array(
					'id'          => $portable_id,
					'path'        => $path,
					'altText'     => (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
					'caption'     => get_post( $attachment_id )->post_excerpt,
					'description' => get_post( $attachment_id )->post_content,
				);
			}
			$overrides[ $path ] = $file;
		}
		if ( isset( $source['entities'] ) ) {
			$source['entities'] = ( new PortableEntityDocument() )->validate( $source['entities'] );
		}
	}

	/**
	 * Exports byte changes for media records already mapped to WordPress attachments.
	 *
	 * @param array<string, mixed> $source Portable snapshot.
	 * @param string               $source_directory Source checkout root.
	 * @return array<string, string> Safe public-relative paths mapped to local attachment files.
	 * @throws \InvalidArgumentException When source and attachment bytes diverge.
	 * @throws \RuntimeException When a mapped attachment cannot be fingerprinted.
	 */
	private function merge_local_media_bytes( array &$source, string $source_directory ): array {
		$overrides = array();
		foreach ( $source['entities']['media'] ?? array() as $media ) {
			$matches = get_posts(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'posts_per_page' => 2,
					'fields'         => 'ids',
					'meta_key'       => '_staticberg_source_media_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Resolve only explicit stable portable-media mappings.
					'meta_value'     => $media['id'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Resolve only explicit stable portable-media mappings.
				)
			);
			if ( 1 < count( $matches ) ) {
				throw new \InvalidArgumentException( 'A portable media ID maps to multiple WordPress attachments.' );
			}
			if ( empty( $matches ) ) {
				continue;
			}
			$attachment_id = (int) $matches[0];
			$baseline      = get_post_meta( $attachment_id, '_staticberg_source_media_baseline', true );
			$attachment    = get_attached_file( $attachment_id );
			$source_path   = $source_directory . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $media['path'] );
			$source_hash   = is_file( $source_path ) ? hash_file( 'sha256', $source_path ) : false;
			$local_hash    = is_string( $attachment ) && is_file( $attachment ) ? hash_file( 'sha256', $attachment ) : false;
			if ( ! is_string( $baseline ) || ! is_string( $local_hash ) ) {
				throw new \RuntimeException( 'A mapped portable attachment or source baseline is missing.' );
			}
			if ( ! is_string( $source_hash ) ) {
				if ( hash_equals( $baseline, $local_hash ) ) {
					$overrides[ $media['path'] ] = $attachment;
					continue; // Newly adopted media has no file in the original checkout yet.
				}
				throw new \RuntimeException( 'A mapped portable source media file is missing.' );
			}
			if ( hash_equals( $baseline, $local_hash ) || hash_equals( $source_hash, $local_hash ) ) {
				continue;
			}
			if ( ! hash_equals( $baseline, $source_hash ) ) {
				throw new \InvalidArgumentException( 'Portable media has conflicting source and WordPress attachment changes.' );
			}
			$overrides[ $media['path'] ] = $attachment;
		}
		return $overrides;
	}

	/**
	 * Includes assigned public terms and category ancestors in the portable entity file.
	 *
	 * @param \WP_Post             $post Managed published content.
	 * @param array<string, mixed> $source Source snapshot updated with referenced terms.
	 * @throws \InvalidArgumentException|\RuntimeException When taxonomy data cannot be read or normalized.
	 */
	private function include_assigned_terms( \WP_Post $post, array &$source ): void {
		$terms = wp_get_object_terms( $post->ID, array( 'category', 'post_tag' ) );
		if ( is_wp_error( $terms ) ) {
			throw new \RuntimeException( 'WordPress could not read taxonomy terms for source export.' );
		}
		if ( array() === $terms ) {
			return;
		}
		if ( ! isset( $source['entities'] ) ) {
			$source['entities'] = array(
				'formatVersion' => 1,
				'categories'    => array(),
				'tags'          => array(),
			);
		}
		$mapper = new PortableTermMapper();
		foreach ( $terms as $term ) {
			$this->append_term_and_parents( (int) $term->term_id, $source['entities'], $mapper, array() );
		}
		$source['entities'] = ( new PortableEntityDocument() )->validate( $source['entities'] );
	}

	/**
	 * Adds a portable term and any parent categories not already present in source.
	 *
	 * @param int                  $term_id WordPress term ID.
	 * @param array<string, mixed> $entities Mutable portable entity data.
	 * @param PortableTermMapper   $mapper Term UUID mapper.
	 * @param array<int, true>     $visited Term IDs in the current parent chain.
	 * @throws \InvalidArgumentException When the parent chain is invalid.
	 */
	private function append_term_and_parents( int $term_id, array &$entities, PortableTermMapper $mapper, array $visited ): void {
		if ( isset( $visited[ $term_id ] ) ) {
			throw new \InvalidArgumentException( 'The WordPress category hierarchy contains a cycle.' );
		}
		$visited[ $term_id ] = true;
		$term                = get_term( $term_id );
		if ( ! $term instanceof \WP_Term || ! in_array( $term->taxonomy, array( 'category', 'post_tag' ), true ) ) {
			throw new \InvalidArgumentException( 'A content assignment references an unsupported taxonomy term.' );
		}
		$portable_id = $mapper->get_or_create( $term_id );
		$collection  = 'category' === $term->taxonomy ? 'categories' : 'tags';
		foreach ( $entities[ $collection ] as $existing ) {
			if ( $portable_id === $existing['id'] ) {
				return;
			}
		}

		$record = array(
			'id'          => $portable_id,
			'name'        => $term->name,
			'slug'        => $term->slug,
			'description' => $term->description,
		);
		if ( 'category' === $term->taxonomy && 0 < (int) $term->parent ) {
			$this->append_term_and_parents( (int) $term->parent, $entities, $mapper, $visited );
			$record['parentId'] = $mapper->get_or_create( (int) $term->parent );
		}
		$entities[ $collection ][] = $record;
	}

	/**
	 * Merges local term edits against the last import baseline and the current source record.
	 *
	 * @param array<string, mixed> $source Source snapshot updated with local-only term changes.
	 * @throws \InvalidArgumentException When source and workspace term edits conflict.
	 */
	private function merge_local_term_edits( array &$source ): void {
		if ( ! isset( $source['entities'] ) ) {
			return;
		}
		$mapper = new PortableTermMapper();
		foreach ( array(
			'categories' => 'category',
			'tags'       => 'post_tag',
		) as $collection => $taxonomy ) {
			foreach ( $source['entities'][ $collection ] as $index => $source_record ) {
				$mapping = $mapper->find( $source_record['id'] );
				if ( null === $mapping ) {
					continue; // Source-owned entities are preserved when absent from this workspace.
				}
				if ( $taxonomy !== $mapping['taxonomy'] ) {
					throw new \InvalidArgumentException( 'A portable entity is mapped to a different WordPress taxonomy.' );
				}
				$term     = get_term( $mapping['term_id'], $taxonomy );
				$baseline = get_term_meta( $mapping['term_id'], '_staticberg_source_baseline', true );
				if ( ! $term instanceof \WP_Term ) {
					continue;
				}
				$local_record = array(
					'id'          => $source_record['id'],
					'name'        => $term->name,
					'slug'        => $term->slug,
					'description' => $term->description,
				);
				if ( 'category' === $taxonomy && 0 < (int) $term->parent ) {
					$parent_id = get_term_meta( (int) $term->parent, '_staticberg_source_id', true );
					if ( ! is_string( $parent_id ) || ! wp_is_uuid( $parent_id, 4 ) ) {
						throw new \InvalidArgumentException( 'An exported category has an unlinked parent category.' );
					}
					$local_record['parentId'] = $parent_id;
				}
				$source_hash = $this->term_hash( $source_record );
				$local_hash  = $this->term_hash( $local_record );
				if ( hash_equals( $source_hash, $local_hash ) ) {
					continue;
				}
				if ( is_string( $baseline ) && '' !== $baseline && hash_equals( $baseline, $local_hash ) ) {
					continue; // Preserve a source-only taxonomy change until the workspace imports it.
				}
				if ( ! is_string( $baseline ) || '' === $baseline || ! hash_equals( $baseline, $source_hash ) ) {
					throw new \InvalidArgumentException( sprintf( 'Portable taxonomy term "%s" has conflicting source and workspace edits.', $source_record['slug'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Slug comes from validated source data; CLI adapters escape diagnostics.
				}
				$source['entities'][ $collection ][ $index ] = $local_record;
			}
		}
		$source['entities'] = ( new PortableEntityDocument() )->validate( $source['entities'] );
	}

	/**
	 * Hashes shared portable taxonomy fields for source/workspace comparison.
	 *
	 * @param array<string, mixed> $record Portable taxonomy record.
	 * @return string SHA-256 digest.
	 */
	private function term_hash( array $record ): string {
		$fields = array(
			'name'        => $record['name'],
			'slug'        => $record['slug'],
			'description' => $record['description'] ?? '',
			'parentId'    => $record['parentId'] ?? null,
		);
		return hash( 'sha256', (string) wp_json_encode( $fields ) );
	}

	/**
	 * Reads published records in bounded, deterministic batches.
	 *
	 * @param string $post_type Supported WordPress content type.
	 * @return list<\WP_Post> Published posts/pages.
	 */
	private function published_posts( string $post_type ): array {
		$posts = array();
		$page  = 1;
		do {
			$query = new \WP_Query(
				array(
					'fields'                 => 'all',
					'no_found_rows'          => false,
					'order'                  => 'ASC',
					'orderby'                => 'ID',
					'paged'                  => $page,
					'post_status'            => 'publish',
					'post_type'              => $post_type,
					'posts_per_page'         => 100,
					'update_post_meta_cache' => true,
					'update_post_term_cache' => false,
				)
			);
			foreach ( $query->posts as $post ) {
				$posts[] = $post;
			}
			++$page;
		} while ( $query->max_num_pages >= $page );

		return $posts;
	}

	/**
	 * Converts one published WordPress post/page to portable content frontmatter and body.
	 *
	 * @param \WP_Post                                                    $post Published WordPress content.
	 * @param string                                                      $portable_id Stable Staticberg UUID.
	 * @param array{metadata: array<string, mixed>, content: string}|null $source_record Existing portable record, if any.
	 * @param string[]                                                    $included_page_ids Source page UUIDs available for parent references.
	 * @return array{metadata: array<string, mixed>, content: string} Portable content record.
	 * @throws \InvalidArgumentException When a featured attachment lacks a portable media mapping.
	 */
	private function record_from_post( \WP_Post $post, string $portable_id, ?array $source_record, array $included_page_ids = array() ): array {
		$metadata = array(
			'id'     => $portable_id,
			'title'  => $post->post_title,
			'slug'   => $post->post_name,
			'date'   => $this->format_post_date( $post->post_date_gmt, $post->post_date ),
			'status' => 'published',
		);
		$term_ids = ( new PortableTermMapper() )->portable_ids_for_post( $post->ID );
		if ( array() !== $term_ids ) {
			$metadata['termIds'] = $term_ids;
		}
		if ( '' !== $post->post_excerpt ) {
			$metadata['excerpt'] = $post->post_excerpt;
		}
		if ( '' !== $post->post_modified_gmt && '0000-00-00 00:00:00' !== $post->post_modified_gmt ) {
			$metadata['modified'] = $this->format_post_date( $post->post_modified_gmt, $post->post_modified );
		}
		if ( 0 !== (int) $post->menu_order ) {
			$metadata['menuOrder'] = (int) $post->menu_order;
		}
		if ( 0 < (int) $post->post_parent ) {
			$parent_id = get_post_meta( (int) $post->post_parent, '_staticberg_source_id', true );
			if ( is_string( $parent_id ) && wp_is_uuid( $parent_id, 4 ) && in_array( $parent_id, $included_page_ids, true ) ) {
				$metadata['parentId'] = $parent_id;
			}
		}
		$template = 'page' === $post->post_type ? get_page_template_slug( $post->ID ) : '';
		if ( '' !== $template ) {
			$metadata['template'] = $template;
		}
		$author_id = ( new PortableAuthorMapper() )->portable_id( (int) $post->post_author );
		if ( null !== $author_id ) {
			$metadata['authorIds'] = array( $author_id );
		}
		$thumbnail_id = (int) get_post_thumbnail_id( $post->ID );
		if ( 0 < $thumbnail_id ) {
			$featured_media_id = get_post_meta( $thumbnail_id, '_staticberg_source_media_id', true );
			if ( ! is_string( $featured_media_id ) || ! wp_is_uuid( $featured_media_id, 4 ) ) {
				throw new \InvalidArgumentException( sprintf( 'Featured image on "%s" has no portable media mapping.', $post->post_name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The validated post slug is diagnostic context and command output escapes it.
			}
			$metadata['featuredMediaId'] = $featured_media_id;
		}
		if ( null !== $source_record ) {
			foreach ( $source_record['metadata'] as $field => $value ) {
				if ( ! array_key_exists( $field, $metadata ) && ! in_array( $field, array( 'id', 'title', 'slug', 'date', 'modified', 'status', 'excerpt', 'menuOrder', 'parentId', 'template', 'authorIds', 'termIds', 'featuredMediaId' ), true ) ) {
					$metadata[ $field ] = $value;
				}
			}
		}
		return array(
			'metadata' => $metadata,
			'content'  => ( new PortablePatternReferences() )->to_portable( ( new PortableSiteUrlReferences() )->to_portable( ( new PortableMediaReferences() )->to_portable( $post->post_content ) ) ),
		);
	}

	/**
	 * Formats a WordPress local/GMT date as an explicit RFC 3339 timestamp.
	 *
	 * @param string $gmt_date Stored GMT date.
	 * @param string $local_date Stored local date.
	 * @return string RFC 3339 timestamp.
	 */
	private function format_post_date( string $gmt_date, string $local_date ): string {
		if ( '' !== $gmt_date && '0000-00-00 00:00:00' !== $gmt_date ) {
			return gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $gmt_date . ' UTC' ) );
		}
		return ( new \DateTimeImmutable( $local_date, wp_timezone() ) )->format( DATE_RFC3339 );
	}

	/**
	 * Converts source frontmatter into the same normalized fields used by importer baselines.
	 *
	 * @param array{metadata: array<string, mixed>, content: string} $record Portable content record.
	 * @return array<string, mixed> Normalized WordPress fields.
	 */
	private function wordpress_data_from_record( array $record ): array {
		$metadata = $record['metadata'];
		$date     = new \DateTimeImmutable( $metadata['date'] );
		return array(
			'post_content'      => ( new PortablePatternReferences() )->to_portable( ( new PortableSiteUrlReferences() )->to_portable( $record['content'] ) ),
			'post_date'         => $date->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' ),
			'post_excerpt'      => $metadata['excerpt'] ?? '',
			'post_name'         => $metadata['slug'],
			'post_status'       => 'publish',
			'post_title'        => $metadata['title'],
			'menu_order'        => $metadata['menuOrder'] ?? 0,
			'featured_media_id' => $metadata['featuredMediaId'] ?? '',
			'parent_id'         => $metadata['parentId'] ?? '',
			'page_template'     => $metadata['template'] ?? '',
			'author_ids'        => $metadata['authorIds'] ?? array(),
		);
	}

	/**
	 * Converts current WordPress content to normalized fields for baseline comparison.
	 *
	 * @param \WP_Post $post Published WordPress content.
	 * @return array<string, mixed> Normalized WordPress fields.
	 */
	private function wordpress_data_from_post( \WP_Post $post ): array {
		return array(
			'post_content'      => ( new PortablePatternReferences() )->to_portable( ( new PortableSiteUrlReferences() )->to_portable( ( new PortableMediaReferences() )->to_portable( $post->post_content ) ) ),
			'post_date'         => $post->post_date,
			'post_excerpt'      => $post->post_excerpt,
			'post_name'         => $post->post_name,
			'post_status'       => $post->post_status,
			'post_title'        => $post->post_title,
			'menu_order'        => (int) $post->menu_order,
			'featured_media_id' => $this->portable_featured_media_id( $post->ID ),
			'parent_id'         => $this->portable_parent_id( (int) $post->post_parent ),
			'page_template'     => 'page' === $post->post_type ? get_page_template_slug( $post->ID ) : '',
			'author_ids'        => $this->portable_author_ids( (int) $post->post_author ),
		);
	}

	/**
	 * Produces the same deterministic hash used by source import baselines.
	 *
	 * @param array<string, mixed> $data WordPress content fields.
	 * @param string[]             $term_ids Portable category/tag IDs assigned to the content.
	 * @return string SHA-256 digest.
	 * @throws \RuntimeException When fields cannot be encoded for comparison.
	 */
	private function content_hash( array $data, array $term_ids = array() ): string {
		$fields = array(
			'post_content'      => $data['post_content'] ?? '',
			'post_date'         => $data['post_date'] ?? '',
			'post_excerpt'      => $data['post_excerpt'] ?? '',
			'post_name'         => $data['post_name'] ?? '',
			'post_status'       => $data['post_status'] ?? '',
			'post_title'        => $data['post_title'] ?? '',
			'menu_order'        => $data['menu_order'] ?? 0,
			'term_ids'          => $term_ids,
			'featured_media_id' => $data['featured_media_id'] ?? '',
			'parent_id'         => $data['parent_id'] ?? '',
			'page_template'     => $data['page_template'] ?? '',
			'author_ids'        => $data['author_ids'] ?? array(),
		);
		sort( $fields['term_ids'], SORT_STRING );
		$encoded = wp_json_encode( $fields );
		if ( ! is_string( $encoded ) ) {
			throw new \RuntimeException( 'Portable content fields could not be encoded for conflict detection.' );
		}
		return hash( 'sha256', $encoded );
	}

	/**
	 * Resolves a WordPress featured attachment to its portable media UUID.
	 *
	 * @param int $post_id Published WordPress content ID.
	 * @return string Portable media UUID or empty when no featured image exists.
	 */
	private function portable_featured_media_id( int $post_id ): string {
		$attachment_id = (int) get_post_thumbnail_id( $post_id );
		if ( 0 === $attachment_id ) {
			return '';
		}
		$portable_id = get_post_meta( $attachment_id, '_staticberg_source_media_id', true );
		return is_string( $portable_id ) && '' !== $portable_id ? $portable_id : 'unmapped:' . $attachment_id;
	}

	/**
	 * Resolves a page parent to its portable identifier for three-way comparison.
	 *
	 * @param int $parent_id WordPress parent page ID.
	 * @return string Portable UUID or an unlinked-parent sentinel.
	 */
	private function portable_parent_id( int $parent_id ): string {
		if ( 0 === $parent_id ) {
			return '';
		}
		$portable_id = get_post_meta( $parent_id, '_staticberg_source_id', true );
		return is_string( $portable_id ) && wp_is_uuid( $portable_id, 4 ) ? $portable_id : 'unmapped:' . $parent_id;
	}

	/**
	 * Returns the portable identity for a mapped WordPress author.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return list<string> Portable author UUIDs.
	 */
	private function portable_author_ids( int $user_id ): array {
		$portable_id = ( new PortableAuthorMapper() )->portable_id( $user_id );
		return null === $portable_id ? array() : array( $portable_id );
	}

	/**
	 * Replaces one record by stable ID while preserving deterministic collection order.
	 *
	 * @param list<array{metadata: array<string, mixed>, content: string}> $records Existing records.
	 * @param array{metadata: array<string, mixed>, content: string}       $replacement Updated record.
	 * @return list<array{metadata: array<string, mixed>, content: string}> Updated records.
	 * @throws \InvalidArgumentException When the source record disappeared.
	 */
	private function replace_record( array $records, array $replacement ): array {
		foreach ( $records as $index => $record ) {
			if ( $record['metadata']['id'] === $replacement['metadata']['id'] ) {
				$records[ $index ] = $replacement;
				return $records;
			}
		}
		throw new \InvalidArgumentException( 'A source record disappeared during export preflight.' );
	}
}
