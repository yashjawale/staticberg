<?php
/**
 * Imports the supported published post and page subset from portable source.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

use Staticberg\Cli\CLI;

/**
 * Preflights source identity and local conflicts before changing WordPress content.
 */
final class PortableSourceImporter {
	/**
	 * Site option that records which portable source owns the managed workspace.
	 *
	 * @var string
	 */
	private const SOURCE_OPTION = 'staticberg_source_identity';

	/**
	 * Post meta key containing the last imported content baseline.
	 *
	 * @var string
	 */
	private const BASELINE_META = '_staticberg_source_baseline';

	/**
	 * Imports a validated snapshot, updating only records already mapped to its stable IDs.
	 *
	 * @param array{configuration: array<string, mixed>, posts: list<array{metadata: array<string, mixed>, content: string}>, pages: list<array{metadata: array<string, mixed>, content: string}>} $source Validated source snapshot.
	 * @param string|null                                                                                                                                                                          $source_directory Source root required when importing media entities.
	 * @param bool                                                                                                                                                                                 $replace_conflicts Explicitly replace divergent mapped records.
	 * @return array{created: int, updated: int, unchanged: int} Import summary.
	 * @throws \InvalidArgumentException When the source contains unsupported entities or conflicts.
	 * @throws \RuntimeException When a WordPress write fails or rollback is incomplete.
	 */
	public function import( array $source, ?string $source_directory = null, bool $replace_conflicts = false ): array {
		$this->assert_supported_snapshot( $source );
		$patterns_sync = new PortablePatternsSync();
		$patterns_plan = $patterns_sync->prepare( $source['patterns'] ?? null );
		$site_id       = $source['configuration']['site']['id'];
		$identity      = get_option( self::SOURCE_OPTION, '' );
		if ( '' !== $identity && $site_id !== $identity ) {
			throw new \InvalidArgumentException( 'This WordPress workspace is linked to a different portable source site.' );
		}
		$settings_sync           = new PortableSiteSettingsSync();
		$settings_plan           = $settings_sync->prepare_import( $source['configuration'] );
		$identity_assets_sync    = new PortableSiteIdentityAssetsSync();
		$identity_assets_plan    = $identity_assets_sync->prepare_import( $source['configuration'] );
		$design_assets_sync      = new PortableDesignAssetsSync();
		$design_assets_plan      = $design_assets_sync->prepare_import( $source['themeCustomizations'] ?? null, $source_directory );
		$resolved_customizations = $design_assets_plan['customizations'];
		$global_styles_sync      = new PortableGlobalStylesSync();
		$global_styles_plan      = $global_styles_sync->prepare( $source['configuration'], $resolved_customizations );
		$block_templates_sync    = new PortableBlockTemplatesSync();
		$block_templates_plan    = $block_templates_sync->prepare( $source['configuration'], $resolved_customizations );
		$navigation_sync         = new PortableNavigationSync();
		$taxonomy_importer       = new PortableTaxonomyImporter();
		$taxonomy_plan           = $taxonomy_importer->prepare( $source['entities'] ?? array() );
		$source_term_ids         = array();
		foreach ( $taxonomy_plan as $term ) {
			$source_term_ids[ $term['id'] ] = true;
		}
		$source_media_ids = array();
		foreach ( $source['entities']['media'] ?? array() as $media ) {
			$source_media_ids[ $media['id'] ] = true;
		}
		$source_page_ids = array();
		foreach ( $source['pages'] as $page_record ) {
			$source_page_ids[ $page_record['metadata']['id'] ] = true;
		}
		$navigation_plan = $navigation_sync->prepare( $resolved_customizations, $source_page_ids );

		$mapper   = new PortableIdMapper();
		$plan     = array();
		$seen_ids = array();
		foreach ( array( 'posts', 'pages' ) as $collection ) {
			$post_type = 'posts' === $collection ? 'post' : 'page';
			foreach ( $source[ $collection ] as $record ) {
				$metadata = $record['metadata'];
				$id       = $metadata['id'];
				if ( isset( $seen_ids[ $id ] ) ) {
					throw new \InvalidArgumentException( 'Portable content IDs must be unique across the source.' );
				}
				$seen_ids[ $id ] = true;
				$this->assert_supported_record( $metadata, $source_media_ids, $source_page_ids, $post_type );
				( new PortableMediaReferences() )->validate( $record['content'], $source_media_ids );
				$term_ids = $metadata['termIds'] ?? array();
				foreach ( $term_ids as $term_id ) {
					if ( ! isset( $source_term_ids[ $term_id ] ) ) {
						throw new \InvalidArgumentException( 'A content term reference is missing from the portable entity document.' );
					}
				}
				$post_id       = $mapper->find_post_id( $id );
				$baseline      = '';
				$data          = $this->wordpress_data( $metadata, $record['content'] );
				$incoming_hash = $this->content_hash( $data, $term_ids );
				if ( 0 === $post_id ) {
					$this->assert_slug_available( $post_type, $metadata['slug'] );
					$action = 'create';
				} else {
					$post = get_post( $post_id );
					if ( ! $post instanceof \WP_Post || $post_type !== $post->post_type ) {
						throw new \InvalidArgumentException( 'A portable ID is mapped to a different WordPress content type.' );
					}
					$baseline      = get_post_meta( $post_id, self::BASELINE_META, true );
					$current_terms = ( new PortableTermMapper() )->portable_ids_for_post( $post_id );
					$current_hash  = $this->content_hash( $this->post_data( $post ), $current_terms );
					if ( ! is_string( $baseline ) || '' === $baseline ) {
						if ( hash_equals( $current_hash, $incoming_hash ) ) {
							$action = 'converged';
						} elseif ( $replace_conflicts ) {
							$action = 'replace';
						} else {
							throw new \InvalidArgumentException( 'A managed WordPress item has no import baseline and differs from source; refusing an unsafe replacement.' );
						}
					} elseif ( hash_equals( $baseline, $current_hash ) ) {
						$action = hash_equals( $baseline, $incoming_hash ) ? 'unchanged' : 'update';
					} elseif ( hash_equals( $baseline, $incoming_hash ) ) {
						$action = 'local-only';
					} elseif ( hash_equals( $current_hash, $incoming_hash ) ) {
						$action = 'converged';
					} elseif ( $replace_conflicts ) {
						$action = 'replace';
					} else {
						throw new \InvalidArgumentException( sprintf( 'Portable content "%s" has conflicting local and incoming edits.', $metadata['slug'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Slugs are validated source path segments; user-facing adapters escape diagnostics.
					}
				}
				$plan[] = array(
					'action'            => $action,
					'baseline'          => $baseline,
					'data'              => $data,
					'id'                => $id,
					'incoming_hash'     => $incoming_hash,
					'term_ids'          => $term_ids,
					'post_id'           => $post_id,
					'post_type'         => $post_type,
					'featured_media_id' => $metadata['featuredMediaId'] ?? '',
					'has_parent_id'     => array_key_exists( 'parentId', $metadata ),
					'has_template'      => array_key_exists( 'template', $metadata ),
				);
			}
		}

		$created                  = array();
		$backups                  = array();
		$taxonomy_state           = array(
			'term_map' => array(),
			'created'  => array(),
			'backups'  => array(),
		);
		$summary                  = array(
			'created'   => 0,
			'updated'   => 0,
			'unchanged' => 0,
		);
		$settings_backup          = $settings_sync->capture_backup();
		$identity_assets_backup   = $identity_assets_sync->capture();
		$global_styles_backup     = $global_styles_sync->capture( $global_styles_plan );
		$global_styles_created_id = 0;
		$block_templates_state    = $block_templates_sync->capture( $block_templates_plan );
		$navigation_state         = $navigation_sync->capture( $navigation_plan );
		$media_importer           = new PortableMediaImporter();
		$media_state              = array(
			'created'  => array(),
			'mappings' => array(),
		);
		$design_assets_state      = array();
		$patterns_state           = $patterns_sync->capture( $patterns_plan );
		try {
			$taxonomy_importer->apply( $taxonomy_plan, $taxonomy_state );
			if ( ! empty( $source['entities']['media'] ) ) {
				if ( null === $source_directory || false === realpath( $source_directory ) ) {
					throw new \InvalidArgumentException( 'A source directory is required to import portable media files.' );
				}
				$media_importer->apply( $source['entities'], (string) realpath( $source_directory ), $media_state );
			}
			$patterns_sync->apply( $patterns_plan, $patterns_state, $media_state['mappings'] );
			$block_templates_sync->resolve_pattern_references( $block_templates_plan, $patterns_state['post_ids'] );
			$navigation_sync->resolve_pattern_references( $navigation_plan, $patterns_state['post_ids'] );
			foreach ( $plan as $plan_index => $item ) {
				if ( 'local-only' === $item['action'] || 'unchanged' === $item['action'] ) {
					++$summary['unchanged'];
					continue;
				}
				if ( 'converged' === $item['action'] ) {
					$converged_post = get_post( $item['post_id'] );
					if ( ! $converged_post instanceof \WP_Post ) {
						throw new \RuntimeException( 'A converged WordPress item disappeared before its source baseline could be saved.' );
					}
					$backups[ $item['post_id'] ] = $this->capture_post_backup( $converged_post, $item['baseline'] );
					update_post_meta( $item['post_id'], self::BASELINE_META, $item['incoming_hash'] );
					if ( get_post_meta( $item['post_id'], self::BASELINE_META, true ) !== $item['incoming_hash'] ) {
						throw new \RuntimeException( 'The converged portable content baseline could not be saved.' );
					}
					++$summary['unchanged'];
					continue;
				}
				if ( 'create' === $item['action'] ) {
					$post_data = array_merge(
						$item['data'],
						array(
							'meta_input' => array( '_staticberg_source_id' => $item['id'] ),
							'post_type'  => $item['post_type'],
						)
					);
					unset( $post_data['featured_media_id'], $post_data['parent_id'], $post_data['author_ids'] );
					$post_data['post_content'] = ( new PortablePatternReferences() )->to_wordpress( ( new PortableMediaReferences() )->to_wordpress( $post_data['post_content'], $media_state['mappings'] ), $patterns_state['post_ids'] );
					$post_id                   = wp_insert_post( wp_slash( $post_data ), true );
					if ( is_wp_error( $post_id ) || ! is_int( $post_id ) || $post_id < 1 ) {
						$error = is_wp_error( $post_id ) ? ': ' . $post_id->get_error_message() : '.';
						throw new \RuntimeException( 'WordPress could not create a portable content record' . $error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WordPress error is retained for internal diagnostics; the CLI/admin boundary escapes output.
					}
					$created[]                      = (int) $post_id;
					$plan[ $plan_index ]['post_id'] = (int) $post_id;
					( new PortableIdMapper() )->assign( (int) $post_id, $item['id'] );
					( new PortableTermMapper() )->set_post_terms( (int) $post_id, $item['term_ids'], $taxonomy_state['term_map'] );
					$this->set_featured_media( (int) $post_id, $item['featured_media_id'], $media_state['mappings'] );
					$baseline = $this->content_hash( $item['data'], $item['term_ids'] );
					update_post_meta( (int) $post_id, self::BASELINE_META, $baseline );
					if ( get_post_meta( (int) $post_id, self::BASELINE_META, true ) !== $baseline ) {
						throw new \RuntimeException( 'The portable content import baseline could not be saved.' );
					}
					++$summary['created'];
					continue;
				}

				$post = get_post( $item['post_id'] );
				if ( ! $post instanceof \WP_Post ) {
					throw new \RuntimeException( 'A mapped WordPress item disappeared after source preflight.' );
				}
				$backups[ $item['post_id'] ] = $this->capture_post_backup( $post, $item['baseline'] );
				$update_data                 = array_merge( $item['data'], array( 'ID' => $item['post_id'] ) );
				unset( $update_data['featured_media_id'], $update_data['parent_id'], $update_data['author_ids'] );
				$update_data['post_content'] = ( new PortablePatternReferences() )->to_wordpress( ( new PortableMediaReferences() )->to_wordpress( $update_data['post_content'], $media_state['mappings'] ), $patterns_state['post_ids'] );
				$updated_id                  = wp_update_post( wp_slash( $update_data ), true );
				if ( is_wp_error( $updated_id ) || ! is_int( $updated_id ) || $updated_id < 1 ) {
					$error = is_wp_error( $updated_id ) ? ': ' . $updated_id->get_error_message() : '.';
					throw new \RuntimeException( 'WordPress could not update a portable content record' . $error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WordPress error is retained for internal diagnostics; the CLI/admin boundary escapes output.
				}
				( new PortableTermMapper() )->set_post_terms( $item['post_id'], $item['term_ids'], $taxonomy_state['term_map'] );
				$this->set_featured_media( $item['post_id'], $item['featured_media_id'], $media_state['mappings'] );
				$new_baseline = $this->content_hash( $item['data'], $item['term_ids'] );
				update_post_meta( $item['post_id'], self::BASELINE_META, $new_baseline );
				if ( get_post_meta( $item['post_id'], self::BASELINE_META, true ) !== $new_baseline ) {
					throw new \RuntimeException( 'The portable content import baseline could not be updated.' );
				}
				++$summary['updated'];
			}
			$settings_sync->apply_import( $settings_plan );
			$identity_assets_sync->apply_import( $identity_assets_plan, $media_state['mappings'] );
			$this->apply_page_relationships( $plan );
			$design_assets_sync->apply_import( $design_assets_plan, $design_assets_state );
			$global_styles_sync->apply( $global_styles_plan, $global_styles_created_id );
			$navigation_sync->apply( $navigation_plan, $navigation_state );
			$block_templates_sync->apply( $block_templates_plan, $block_templates_state );
			if ( '' === $identity && false === add_option( self::SOURCE_OPTION, $site_id, '', false ) ) {
				$stored_identity = get_option( self::SOURCE_OPTION, '' );
				if ( $stored_identity !== $site_id ) {
					throw new \RuntimeException( 'The portable source identity could not be linked to this WordPress workspace.' );
				}
			}
		} catch ( \Throwable $exception ) {
			$rollback_failed = false;
			if ( ! $patterns_sync->rollback( $patterns_state ) ) {
				$rollback_failed = true;
			}
			if ( ! $design_assets_sync->rollback( $design_assets_state ) ) {
				$rollback_failed = true;
			}
			if ( ! $settings_sync->rollback( $settings_backup ) ) {
				$rollback_failed = true;
			}
			if ( ! $identity_assets_sync->rollback( $identity_assets_backup ) ) {
				$rollback_failed = true;
			}
			if ( ! $global_styles_sync->rollback( $global_styles_backup, $global_styles_created_id ) ) {
				$rollback_failed = true;
			}
			if ( ! $block_templates_sync->rollback( $block_templates_state ) ) {
				$rollback_failed = true;
			}
			if ( ! $navigation_sync->rollback( $navigation_state ) ) {
				$rollback_failed = true;
			}
			foreach ( array_reverse( $created ) as $post_id ) {
				if ( false === wp_delete_post( $post_id, true ) ) {
					$rollback_failed = true;
				}
			}
			foreach ( $backups as $post_id => $backup ) {
				$restore_data = array_merge( $backup['data'], array( 'ID' => $post_id ) );
				unset( $restore_data['featured_media_id'], $restore_data['parent_id'], $restore_data['author_ids'] );
				// Relationship rollback uses raw WordPress state; an unmapped local parent has no portable UUID to resolve.
				$restore_data['post_parent'] = $backup['post_parent'];
				$restored                    = wp_update_post( wp_slash( $restore_data ), true );
				if ( is_wp_error( $restored ) || ! is_int( $restored ) || $restored < 1 ) {
					$rollback_failed = true;
				}
				if ( $backup['template_exists'] ) {
					update_post_meta( $post_id, '_wp_page_template', $backup['template'] );
				} else {
					delete_post_meta( $post_id, '_wp_page_template' );
				}
				if ( metadata_exists( 'post', $post_id, '_wp_page_template' ) !== $backup['template_exists'] || ( $backup['template_exists'] && get_post_meta( $post_id, '_wp_page_template', true ) !== $backup['template'] ) ) {
					$rollback_failed = true;
				}
				if ( $backup['baseline_exists'] ) {
					update_post_meta( $post_id, self::BASELINE_META, $backup['baseline'] );
					if ( get_post_meta( $post_id, self::BASELINE_META, true ) !== $backup['baseline'] ) {
						$rollback_failed = true;
					}
				} else {
					delete_post_meta( $post_id, self::BASELINE_META );
					if ( metadata_exists( 'post', $post_id, self::BASELINE_META ) ) {
						$rollback_failed = true;
					}
				}
				if ( ! ( new PortableTermMapper() )->restore_assignments( $post_id, $backup['terms'] ) ) {
					$rollback_failed = true;
				}
				if ( 0 < $backup['thumbnail_id'] ) {
					set_post_thumbnail( $post_id, $backup['thumbnail_id'] );
				} else {
					delete_post_thumbnail( $post_id );
				}
			}
			if ( ! $taxonomy_importer->rollback( $taxonomy_state ) ) {
				$rollback_failed = true;
			}
			if ( ! $media_importer->rollback( $media_state ) ) {
				$rollback_failed = true;
			}
			if ( $rollback_failed ) {
				throw new \RuntimeException( 'The source import failed and WordPress could not fully restore its previous content.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the import failure internally; the boundary displays a safe message.
			}
			throw new \RuntimeException( 'The source import failed; changes made by this import were rolled back.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the import failure internally; the boundary displays a safe message.
		}

		return $summary;
	}

	/**
	 * Permanently removes explicitly selected managed records absent from a source snapshot.
	 *
	 * @param array<string, mixed> $source Validated source snapshot without the selected IDs.
	 * @param string[]             $portable_ids Stable IDs explicitly selected for removal.
	 * @return int Number of removed WordPress records.
	 * @throws \InvalidArgumentException When identity, source membership, mapping, or local baseline is unsafe.
	 * @throws \RuntimeException When WordPress cannot delete a preflighted record.
	 */
	public function remove_records( array $source, array $portable_ids ): int {
		$this->assert_supported_snapshot( $source );
		if ( get_option( self::SOURCE_OPTION, '' ) !== $source['configuration']['site']['id'] ) {
			throw new \InvalidArgumentException( 'This WordPress workspace is not linked to the supplied portable source site.' );
		}
		if ( array() === $portable_ids || count( array_unique( $portable_ids ) ) !== count( $portable_ids ) ) {
			throw new \InvalidArgumentException( 'At least one unique portable ID must be selected for removal.' );
		}
		$source_ids = array();
		foreach ( array( 'posts', 'pages' ) as $collection ) {
			foreach ( $source[ $collection ] as $record ) {
				$source_ids[ $record['metadata']['id'] ] = true;
			}
		}
		$settings = $source['configuration']['site']['settings'] ?? array();
		$plan     = array();
		$mapper   = new PortableIdMapper();
		foreach ( $portable_ids as $portable_id ) {
			if ( ! is_string( $portable_id ) || ! wp_is_uuid( $portable_id, 4 ) || isset( $source_ids[ $portable_id ] ) ) {
				throw new \InvalidArgumentException( 'A selected portable ID is invalid or still present in the source.' );
			}
			if ( in_array( $portable_id, array( $settings['frontPageId'] ?? '', $settings['postsPageId'] ?? '' ), true ) ) {
				throw new \InvalidArgumentException( 'A selected page is still referenced by portable homepage or posts-page settings.' );
			}
			$post_id = $mapper->find_post_id( $portable_id );
			$post    = get_post( $post_id );
			if ( 0 === $post_id || ! $post instanceof \WP_Post || ! in_array( $post->post_type, array( 'post', 'page' ), true ) ) {
				throw new \InvalidArgumentException( 'A selected portable ID does not map to a managed WordPress post or page.' );
			}
			if ( 'page' === $post->post_type && in_array( $post_id, array( (int) get_option( 'page_on_front', 0 ), (int) get_option( 'page_for_posts', 0 ) ), true ) ) {
				throw new \InvalidArgumentException( 'A selected page is still active as the WordPress homepage or posts page; import updated site settings first.' );
			}
			$baseline      = get_post_meta( $post_id, self::BASELINE_META, true );
			$current_terms = ( new PortableTermMapper() )->portable_ids_for_post( $post_id );
			$current_hash  = $this->content_hash( $this->post_data( $post ), $current_terms );
			if ( ! is_string( $baseline ) || '' === $baseline || ! hash_equals( $baseline, $current_hash ) ) {
				throw new \InvalidArgumentException( sprintf( 'Managed content "%s" has local edits; refusing explicit removal.', $post->post_name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validated WordPress slug is diagnostic context and CLI output escapes it.
			}
			$plan[] = $post_id;
		}

		foreach ( $plan as $post_id ) {
			if ( false === wp_delete_post( $post_id, true ) ) {
				throw new \RuntimeException( 'WordPress could not permanently remove a selected managed record.' );
			}
		}
		return count( $plan );
	}

	/**
	 * Ensures source records do not request entities this importer cannot preserve yet.
	 *
	 * @param array<string, mixed> $source Validated source snapshot.
	 * @throws \InvalidArgumentException When source shape or records are invalid.
	 */
	private function assert_supported_snapshot( array $source ): void {
		if ( ! isset( $source['configuration']['site']['id'] ) || ! wp_is_uuid( $source['configuration']['site']['id'], 4 ) ) {
			throw new \InvalidArgumentException( 'A validated source site UUID is required for import.' );
		}
		$expected_keys = array( 'configuration', 'pages', 'posts' );
		if ( isset( $source['dependencies'] ) ) {
			$expected_keys[] = 'dependencies';
			if ( ! is_array( $source['dependencies'] ) ) {
				throw new \InvalidArgumentException( 'The portable dependency lock must be an object.' );
			}
			( new PortableDependencyLock() )->validate( $source['dependencies'] );
		}
		if ( isset( $source['patterns'] ) ) {
			$expected_keys[] = 'patterns';
			if ( ! is_array( $source['patterns'] ) ) {
				throw new \InvalidArgumentException( 'Portable patterns must be a structured document.' );
			}
			( new PortablePatternDocument() )->validate( $source['patterns'] );
		}
		if ( isset( $source['entities'] ) ) {
			$expected_keys[] = 'entities';
			if ( ! is_array( $source['entities'] ) ) {
				throw new \InvalidArgumentException( 'Portable entities must be a structured object.' );
			}
			( new PortableEntityDocument() )->validate( $source['entities'] );
		}
		if ( isset( $source['themeCustomizations'] ) ) {
			$expected_keys[] = 'themeCustomizations';
			if ( ! is_array( $source['themeCustomizations'] ) ) {
				throw new \InvalidArgumentException( 'Portable theme customizations must be structured data.' );
			}
			( new PortableThemeCustomizations() )->validate( $source['themeCustomizations'] );
		}
		sort( $expected_keys, SORT_STRING );
		if ( $expected_keys !== $this->sorted_keys( $source ) || ! is_array( $source['configuration'] ) ) {
			throw new \InvalidArgumentException( 'The import snapshot must contain configuration, posts, and pages only.' );
		}
		( new PortableSourceValidator() )->validate_site_configuration( $source['configuration'] );
		$media_ids = array();
		foreach ( $source['entities']['media'] ?? array() as $media_record ) {
			$media_ids[ $media_record['id'] ] = true;
		}
		foreach ( array( 'logoMediaId', 'iconMediaId' ) as $field ) {
			$media_id = $source['configuration']['site'][ $field ] ?? null;
			if ( null !== $media_id && ! isset( $media_ids[ $media_id ] ) ) {
				throw new \InvalidArgumentException( sprintf( 'site.%s references a media ID missing from entities.json.', $field ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Field name is fixed by the site schema.
			}
		}
		$page_ids     = array();
		$page_parents = array();
		foreach ( array( 'posts', 'pages' ) as $collection ) {
			if ( ! isset( $source[ $collection ] ) || ! is_array( $source[ $collection ] ) || ! array_is_list( $source[ $collection ] ) ) {
				throw new \InvalidArgumentException( 'A validated posts and pages collection is required for import.' );
			}
			foreach ( $source[ $collection ] as $record ) {
				if ( ! is_array( $record ) || array( 'content', 'metadata' ) !== $this->sorted_keys( $record ) || ! is_array( $record['metadata'] ) || ! is_string( $record['content'] ) ) {
					throw new \InvalidArgumentException( 'Every imported content record must contain metadata and content only.' );
				}
				( new PortableContentDocument() )->serialize( $record['metadata'], $record['content'] );
				if ( 'pages' === $collection ) {
					$page_ids[ $record['metadata']['id'] ] = true;
					if ( isset( $record['metadata']['parentId'] ) ) {
						$page_parents[ $record['metadata']['id'] ] = $record['metadata']['parentId'];
					}
				}
			}
		}
		foreach ( array_keys( $page_parents ) as $page_id ) {
			$visited = array();
			$current = $page_id;
			while ( isset( $page_parents[ $current ] ) ) {
				if ( isset( $visited[ $current ] ) ) {
					throw new \InvalidArgumentException( 'Portable page parent references contain a cycle.' );
				}
				$visited[ $current ] = true;
				$current             = $page_parents[ $current ];
			}
		}
		foreach ( array( 'frontPageId', 'postsPageId' ) as $field ) {
			$page_id = $source['configuration']['site']['settings'][ $field ] ?? null;
			if ( null !== $page_id && ! isset( $page_ids[ $page_id ] ) ) {
				throw new \InvalidArgumentException( sprintf( 'site.settings.%s references a page missing from the source.', $field ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Field name is from a fixed schema allowlist.
			}
		}
	}

	/**
	 * Returns sorted keys for exact snapshot-shape checks.
	 *
	 * @param array<string, mixed> $value Candidate structured value.
	 * @return string[] Sorted keys.
	 */
	private function sorted_keys( array $value ): array {
		$keys = array_keys( $value );
		sort( $keys, SORT_STRING );
		return $keys;
	}

	/**
	 * Rejects nonempty portable entity references before any WordPress writes occur.
	 *
	 * @param array<string, mixed> $metadata Portable content metadata.
	 * @param array<string, true>  $source_media_ids Stable IDs declared in the portable media collection.
	 * @param array<string, true>  $source_page_ids Stable IDs declared by portable pages.
	 * @param string               $post_type Current WordPress content type.
	 * @throws \InvalidArgumentException When a source field is not yet supported by the adapter.
	 */
	private function assert_supported_record( array $metadata, array $source_media_ids, array $source_page_ids, string $post_type ): void {
		if ( sanitize_title( $metadata['slug'] ) !== $metadata['slug'] ) {
			throw new \InvalidArgumentException( 'Import requires slugs that WordPress can preserve without normalization.' );
		}
		if ( isset( $metadata['parentId'] ) && ( 'page' !== $post_type || ! isset( $source_page_ids[ $metadata['parentId'] ] ) || $metadata['parentId'] === $metadata['id'] ) ) {
			throw new \InvalidArgumentException( 'Page parentId must reference a different page in the portable source.' );
		}
		if ( isset( $metadata['template'] ) ) {
			if ( 'page' !== $post_type || ! in_array( $metadata['template'], array_values( get_page_templates() ), true ) ) {
				throw new \InvalidArgumentException( 'A portable page template must be available in the active WordPress theme.' );
			}
		}
		if ( isset( $metadata['authorIds'] ) ) {
			( new PortableAuthorMapper() )->resolve( $metadata['authorIds'] );
		}
		if ( isset( $metadata['featuredMediaId'] ) && ! isset( $source_media_ids[ $metadata['featuredMediaId'] ] ) ) {
			throw new \InvalidArgumentException( 'A content featuredMediaId reference is missing from portable media entities.' );
		}
	}

	/**
	 * Ensures creating an item cannot claim an existing, unrelated slug.
	 *
	 * @param string $post_type WordPress content type.
	 * @param string $slug Portable slug.
	 * @throws \InvalidArgumentException When an unrelated item already owns the slug.
	 */
	private function assert_slug_available( string $post_type, string $slug ): void {
		$matches = get_posts(
			array(
				'name'           => $slug,
				'post_type'      => $post_type,
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		if ( ! empty( $matches ) ) {
			throw new \InvalidArgumentException( sprintf( 'The %s slug "%s" is already used by unrelated WordPress content.', $post_type, $slug ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post type is fixed and slug is validated; adapters escape diagnostic output.
		}
	}

	/**
	 * Maps portable frontmatter to supported WordPress post fields.
	 *
	 * @param array<string, mixed> $metadata Portable content metadata.
	 * @param string               $content Native Gutenberg block markup.
	 * @return array<string, mixed> WordPress fields for one post/page.
	 */
	private function wordpress_data( array $metadata, string $content ): array {
		$date = new \DateTimeImmutable( $metadata['date'] );
		$data = array(
			'post_content'      => $content,
			'post_date'         => $date->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' ),
			'post_excerpt'      => $metadata['excerpt'] ?? '',
			'post_name'         => $metadata['slug'],
			'post_status'       => 'publish',
			'post_title'        => $metadata['title'],
			'featured_media_id' => $metadata['featuredMediaId'] ?? '',
			'parent_id'         => $metadata['parentId'] ?? '',
			'page_template'     => $metadata['template'] ?? '',
			'author_ids'        => $metadata['authorIds'] ?? array(),
		);
		if ( isset( $metadata['authorIds'][0] ) ) {
			$data['post_author'] = ( new PortableAuthorMapper() )->resolve( $metadata['authorIds'] )[0];
		}
		if ( isset( $metadata['modified'] ) ) {
			$modified              = new \DateTimeImmutable( $metadata['modified'] );
			$data['post_modified'] = $modified->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' );
		}
		if ( isset( $metadata['menuOrder'] ) ) {
			$data['menu_order'] = $metadata['menuOrder'];
		}

		return $data;
	}

	/**
	 * Captures the fields used for three-way conflict detection and rollback.
	 *
	 * @param \WP_Post $post Existing WordPress post.
	 * @return array<string, mixed> Normalized portable content fields.
	 */
	private function post_data( \WP_Post $post ): array {
		$author_id = ( new PortableAuthorMapper() )->portable_id( (int) $post->post_author );
		return array(
			'post_content'      => ( new PortableSiteUrlReferences() )->to_portable( ( new PortableMediaReferences() )->to_portable( $post->post_content ) ),
			'post_date'         => $post->post_date,
			'post_excerpt'      => $post->post_excerpt,
			'post_modified'     => $post->post_modified,
			'post_name'         => $post->post_name,
			'post_status'       => $post->post_status,
			'post_title'        => $post->post_title,
			'menu_order'        => (int) $post->menu_order,
			'featured_media_id' => $this->portable_featured_media_id( $post->ID ),
			'parent_id'         => $this->portable_parent_id( (int) $post->post_parent ),
			'page_template'     => 'page' === $post->post_type ? get_page_template_slug( $post->ID ) : '',
			'author_ids'        => null === $author_id ? array() : array( $author_id ),
			'post_author'       => (int) $post->post_author,
		);
	}

	/**
	 * Captures one complete WordPress record snapshot for import rollback.
	 *
	 * @param \WP_Post $post Existing managed record.
	 * @param mixed    $baseline Stored portable content baseline.
	 * @return array<string, mixed> Record state required to restore this item after a failed import.
	 */
	private function capture_post_backup( \WP_Post $post, mixed $baseline ): array {
		$post_id = (int) $post->ID;
		return array(
			'data'            => $this->post_data( $post ),
			'post_parent'     => (int) $post->post_parent,
			'template_exists' => metadata_exists( 'post', $post_id, '_wp_page_template' ),
			'template'        => get_post_meta( $post_id, '_wp_page_template', true ),
			'baseline'        => $baseline,
			'baseline_exists' => metadata_exists( 'post', $post_id, self::BASELINE_META ),
			'terms'           => ( new PortableTermMapper() )->assignments_for_post( $post_id ),
			'thumbnail_id'    => (int) get_post_thumbnail_id( $post_id ),
		);
	}

	/**
	 * Hashes normalized WordPress fields into a deterministic import baseline.
	 *
	 * @param array<string, mixed> $data Post fields to hash.
	 * @param string[]             $term_ids Portable category/tag IDs assigned to the content.
	 * @return string SHA-256 hash.
	 * @throws \RuntimeException When the normalized fields cannot be encoded.
	 */
	private function content_hash( array $data, array $term_ids = array() ): string {
		// Hash pattern references by portable UUID so WordPress IDs and parser serialization do not cause false conflicts.
		if ( isset( $data['post_content'] ) && is_string( $data['post_content'] ) ) {
			$data['post_content'] = ( new PortablePatternReferences() )->to_portable( $data['post_content'] );
		}
		$fields = array(
			'post_content'      => '',
			'post_date'         => '',
			'post_excerpt'      => '',
			'post_name'         => '',
			'post_status'       => '',
			'post_title'        => '',
			'menu_order'        => 0,
			'term_ids'          => array(),
			'featured_media_id' => '',
			'parent_id'         => '',
			'page_template'     => '',
			'author_ids'        => array(),
		);
		foreach ( $fields as $field => $default ) {
			$fields[ $field ] = $data[ $field ] ?? $default;
		}
		sort( $term_ids, SORT_STRING );
		$fields['term_ids'] = $term_ids;
		$encoded            = wp_json_encode( $fields );
		if ( ! is_string( $encoded ) ) {
			throw new \RuntimeException( 'Portable content fields could not be encoded for conflict detection.' );
		}
		return hash( 'sha256', $encoded );
	}

	/**
	 * Applies the mapped attachment for a content record's portable featured-media reference.
	 *
	 * @param int                $post_id WordPress post or page ID.
	 * @param string             $portable_id Stable media UUID, or empty when no featured image is set.
	 * @param array<string, int> $media_map Portable media UUID to attachment IDs.
	 * @throws \InvalidArgumentException When a referenced attachment has no mapping.
	 * @throws \RuntimeException When WordPress cannot apply the featured image.
	 */
	private function set_featured_media( int $post_id, string $portable_id, array $media_map ): void {
		if ( '' === $portable_id ) {
			delete_post_thumbnail( $post_id );
			return;
		}
		if ( ! isset( $media_map[ $portable_id ] ) ) {
			throw new \InvalidArgumentException( 'A portable featured media ID has no WordPress attachment mapping.' );
		}
		set_post_thumbnail( $post_id, $media_map[ $portable_id ] );
		if ( (int) get_post_thumbnail_id( $post_id ) !== $media_map[ $portable_id ] ) {
			throw new \RuntimeException( 'The portable featured image could not be assigned.' );
		}
	}

	/**
	 * Reads a post's stable featured-media UUID from its mapped attachment.
	 *
	 * @param int $post_id WordPress post or page ID.
	 * @return string Portable media UUID, or empty when no mapped featured image exists.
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
	 * Resolves a page's WordPress parent to its stable portable UUID.
	 *
	 * @param int $parent_id WordPress page ID.
	 * @return string Portable parent UUID or empty when the page is top-level.
	 */
	private function portable_parent_id( int $parent_id ): string {
		if ( 0 === $parent_id ) {
			return '';
		}
		$portable_id = get_post_meta( $parent_id, '_staticberg_source_id', true );
		return is_string( $portable_id ) && wp_is_uuid( $portable_id, 4 ) ? $portable_id : 'unmapped:' . $parent_id;
	}

	/**
	 * Applies portable page-parent UUIDs after every source page has been mapped.
	 *
	 * @param list<array<string, mixed>> $plan Preflighted content import plan, including resolved post IDs.
	 * @throws \RuntimeException When a parent mapping or WordPress update is unavailable.
	 */
	private function apply_page_relationships( array $plan ): void {
		$mapper = new PortableIdMapper();
		foreach ( $plan as $item ) {
			if ( 'page' !== $item['post_type'] || ! in_array( $item['action'], array( 'create', 'update', 'replace' ), true ) ) {
				continue;
			}
			if ( $item['has_parent_id'] ) {
				$parent_id = $this->resolve_parent_id( $item['data']['parent_id'] );
				if ( '' !== $item['data']['parent_id'] && 0 === $parent_id ) {
					throw new \RuntimeException( 'A portable page parent could not be mapped to WordPress.' );
				}
				$updated = wp_update_post(
					array(
						'ID'          => $item['post_id'],
						'post_parent' => $parent_id,
					),
					true
				);
				if ( is_wp_error( $updated ) || (int) $updated !== $item['post_id'] ) {
					throw new \RuntimeException( 'A portable page parent could not be applied.' );
				}
			}
			if ( $item['has_template'] ) {
				$template = $item['data']['page_template'];
				if ( '' === $template ) {
					delete_post_meta( $item['post_id'], '_wp_page_template' );
				} else {
					update_post_meta( $item['post_id'], '_wp_page_template', $template );
				}
			}
		}
	}

	/**
	 * Resolves one portable parent ID to a WordPress page ID.
	 *
	 * @param string $portable_id Parent UUID or empty string.
	 * @return int WordPress page ID, or zero when no mapping exists.
	 */
	private function resolve_parent_id( string $portable_id ): int {
		if ( '' === $portable_id ) {
			return 0;
		}
		if ( ! wp_is_uuid( $portable_id, 4 ) ) {
			return 0;
		}
		return ( new PortableIdMapper() )->find_post_id( $portable_id );
	}
}
