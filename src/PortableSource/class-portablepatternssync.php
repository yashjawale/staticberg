<?php
/**
 * Imports, exports, and conflict-checks synced and unsynced pattern library records.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

/**
 * Manages wp_block posts without using their database IDs as source identity.
 */
final class PortablePatternsSync {
	private const ID_META       = '_staticberg_source_pattern_id';
	private const BASELINE_META = '_staticberg_source_pattern_baseline';
	private const STATUS_META   = 'wp_pattern_sync_status';

	/**
	 * Preflights source patterns and rejects unrelated slug collisions or divergent edits.
	 *
	 * @param array<string, mixed>|null $document Portable patterns document.
	 * @return list<array<string, mixed>> Pattern import plan.
	 * @throws \InvalidArgumentException When pattern identity or workspace state conflicts.
	 */
	public function prepare( ?array $document ): array {
		if ( null === $document ) {
			return array();
		}
		$document = ( new PortablePatternDocument() )->validate( $document );
		$plan     = array();
		foreach ( $document['patterns'] as $pattern ) {
			$this->preflight_categories( $pattern['categories'] ?? array() );
			$post    = $this->find_by_source_id( $pattern['id'] );
			$post_id = $post instanceof \WP_Post ? (int) $post->ID : 0;
			if ( 0 === $post_id ) {
				$slug_matches = get_posts(
					array(
						'post_type'      => 'wp_block',
						'post_status'    => 'any',
						'name'           => $pattern['slug'],
						'posts_per_page' => 2,
						'no_found_rows'  => true,
					)
				);
				if ( $slug_matches ) {
					throw new \InvalidArgumentException( sprintf( 'Pattern slug "%s" already belongs to an unlinked workspace pattern.', $pattern['slug'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The validated slug is used only in a diagnostic.
				}
			}
			$baseline = 0 < $post_id ? get_post_meta( $post_id, self::BASELINE_META, true ) : null;
			$current  = $post instanceof \WP_Post ? $this->record_from_post( $post, $pattern['id'] ) : null;
			$incoming = $this->hash( $pattern );
			$local    = null === $current ? '' : $this->hash( $current );
			$action   = $this->action_for( $baseline, $local, $incoming, $current, $pattern, $post_id );
			$plan[]   = array(
				'action'   => $action,
				'post_id'  => $post_id,
				'pattern'  => $pattern,
				'hash'     => $incoming,
				'baseline' => $baseline,
			);
		}
		return $plan;
	}

	/**
	 * Captures existing pattern records for transaction rollback.
	 *
	 * @param list<array<string, mixed>> $plan Pattern import plan.
	 * @return array{created: list<int>, backups: array<int, array<string, mixed>>, post_ids: array<string, int>} Transaction state.
	 * @throws \RuntimeException When existing pattern categories cannot be captured.
	 */
	public function capture( array $plan ): array {
		$state = array(
			'created'       => array(),
			'backups'       => array(),
			'post_ids'      => array(),
			'created_terms' => array(),
		);
		foreach ( $plan as $item ) {
			if ( 0 === $item['post_id'] ) {
				continue;
			}
			$post_id                                     = $item['post_id'];
			$state['post_ids'][ $item['pattern']['id'] ] = $post_id;
			if ( isset( $state['backups'][ $post_id ] ) ) {
				continue;
			}
			$category_ids = wp_get_object_terms( $post_id, 'wp_pattern_category', array( 'fields' => 'ids' ) );
			if ( is_wp_error( $category_ids ) ) {
				throw new \RuntimeException( 'Existing pattern categories could not be captured for rollback.' );
			}
			$state['backups'][ $post_id ] = array(
				'post_content'    => get_post_field( 'post_content', $post_id ),
				'post_excerpt'    => get_post_field( 'post_excerpt', $post_id ),
				'post_title'      => get_post_field( 'post_title', $post_id ),
				'post_name'       => get_post_field( 'post_name', $post_id ),
				'post_status'     => get_post_field( 'post_status', $post_id ),
				'id_exists'       => metadata_exists( 'post', $post_id, self::ID_META ),
				'id'              => get_post_meta( $post_id, self::ID_META, true ),
				'baseline_exists' => metadata_exists( 'post', $post_id, self::BASELINE_META ),
				'baseline'        => get_post_meta( $post_id, self::BASELINE_META, true ),
				'status_exists'   => metadata_exists( 'post', $post_id, self::STATUS_META ),
				'sync_status'     => get_post_meta( $post_id, self::STATUS_META, true ),
				'category_ids'    => $category_ids,
			);
		}
		return $state;
	}

	/**
	 * Creates/updates every source pattern and returns stable-ID to local-ID mappings.
	 *
	 * @param list<array<string, mixed>> $plan Pattern import plan.
	 * @param array<string, mixed>       $state Transaction state, updated for rollback.
	 * @param array<string, int>         $media_mappings Portable media UUID to local attachment ID map.
	 * @throws \RuntimeException When WordPress cannot persist a pattern.
	 */
	public function apply( array $plan, array &$state, array $media_mappings = array() ): void {
		foreach ( $plan as $item ) {
			$pattern = $item['pattern'];
			$post_id = (int) $item['post_id'];
			if ( 0 === $post_id && 'apply' === $item['action'] ) {
				$post_id = wp_insert_post(
					array(
						'post_type'    => 'wp_block',
						'post_status'  => 'draft',
						'post_title'   => $pattern['title'],
						'post_name'    => $pattern['slug'],
						'post_content' => '',
						'post_excerpt' => '',
					),
					true
				);
				if ( is_wp_error( $post_id ) || ! is_int( $post_id ) || $post_id < 1 ) {
					throw new \RuntimeException( 'WordPress could not create a portable pattern.' );
				}
				$state['created'][] = $post_id;
				update_post_meta( $post_id, self::ID_META, $pattern['id'] );
				if ( get_post_meta( $post_id, self::ID_META, true ) !== $pattern['id'] ) {
					throw new \RuntimeException( 'A portable pattern ID could not be saved.' );
				}
				$state['post_ids'][ $pattern['id'] ] = $post_id;
			} elseif ( 0 < $post_id ) {
				$state['post_ids'][ $pattern['id'] ] = $post_id;
			}
		}
		$references = new PortablePatternReferences();
		foreach ( $plan as $item ) {
			if ( ! in_array( $item['action'], array( 'apply', 'converged' ), true ) ) {
				continue;
			}
			$pattern = $item['pattern'];
			$post_id = $state['post_ids'][ $pattern['id'] ] ?? 0;
			if ( 0 === $post_id ) {
				throw new \RuntimeException( 'A portable pattern could not be mapped before its content was applied.' );
			}
			$content = ( new PortableMediaReferences() )->to_wordpress( $pattern['content'], $media_mappings );
			$content = $references->to_wordpress( $content, $state['post_ids'] );
			$updated = wp_update_post(
				array(
					'ID'           => $post_id,
					'post_content' => $content,
					'post_title'   => $pattern['title'],
					'post_excerpt' => $pattern['description'] ?? '',
					'post_name'    => $pattern['slug'],
					'post_status'  => 'publish',
				),
				true
			);
			if ( is_wp_error( $updated ) || (int) $updated !== $post_id ) {
				throw new \RuntimeException( 'WordPress could not apply a portable pattern.' );
			}
			$this->set_sync_status( $post_id, $pattern['syncStatus'] );
			$this->set_categories( $post_id, $pattern['categories'] ?? array(), $state );
			update_post_meta( $post_id, self::ID_META, $pattern['id'] );
			update_post_meta( $post_id, self::BASELINE_META, $item['hash'] );
			if ( get_post_meta( $post_id, self::BASELINE_META, true ) !== $item['hash'] ) {
				throw new \RuntimeException( 'A portable pattern baseline could not be saved.' );
			}
		}
	}

	/**
	 * Restores pattern records changed by the matching failed import.
	 *
	 * @param array<string, mixed> $state Captured transaction state.
	 * @return bool Whether all records were restored.
	 */
	public function rollback( array $state ): bool {
		$success = true;
		foreach ( array_reverse( $state['created'] ) as $post_id ) {
			if ( false === wp_delete_post( $post_id, true ) ) {
				$success = false;
			}
		}
		foreach ( $state['backups'] as $post_id => $backup ) {
			$updated = wp_update_post(
				array(
					'ID'           => $post_id,
					'post_content' => $backup['post_content'],
					'post_excerpt' => $backup['post_excerpt'],
					'post_title'   => $backup['post_title'],
					'post_name'    => $backup['post_name'],
					'post_status'  => $backup['post_status'],
				),
				true
			);
			if ( is_wp_error( $updated ) || (int) $updated !== (int) $post_id ) {
				$success = false;
			}
			$this->restore_meta( (int) $post_id, self::ID_META, $backup['id_exists'], $backup['id'] );
			$this->restore_meta( (int) $post_id, self::BASELINE_META, $backup['baseline_exists'], $backup['baseline'] );
			$this->restore_meta( (int) $post_id, self::STATUS_META, $backup['status_exists'], $backup['sync_status'] );
			if ( ! is_wp_error( $backup['category_ids'] ) && is_array( $backup['category_ids'] ) && is_wp_error( wp_set_object_terms( (int) $post_id, array_map( 'intval', $backup['category_ids'] ), 'wp_pattern_category', false ) ) ) {
				$success = false;
			}
		}
		foreach ( array_reverse( $state['created_terms'] ) as $term_id ) {
			$term = get_term( $term_id, 'wp_pattern_category' );
			if ( $term instanceof \WP_Term && 0 === (int) $term->count ) {
				$deleted = wp_delete_term( $term_id, 'wp_pattern_category' );
				if ( false === $deleted || is_wp_error( $deleted ) ) {
					$success = false;
				}
			}
		}
		return $success;
	}

	/**
	 * Rejects category conflicts before any import writes occur.
	 *
	 * @param list<array{slug: string, name: string}> $categories Portable categories.
	 * @throws \InvalidArgumentException When the taxonomy is unavailable or a slug has a different local name.
	 */
	private function preflight_categories( array $categories ): void {
		if ( array() !== $categories && ! taxonomy_exists( 'wp_pattern_category' ) ) {
			throw new \InvalidArgumentException( 'WordPress pattern categories are unavailable on this site.' );
		}
		foreach ( $categories as $category ) {
			$term = get_term_by( 'slug', $category['slug'], 'wp_pattern_category' );
			if ( $term instanceof \WP_Term && $term->name !== $category['name'] ) {
				throw new \InvalidArgumentException( sprintf( 'Pattern category slug "%s" already has a different local name.', $category['slug'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The validated slug is diagnostic context only.
			}
		}
	}

	/**
	 * Creates missing category terms and assigns the exact portable category set.
	 *
	 * @param int                                     $post_id Pattern post ID.
	 * @param list<array{slug: string, name: string}> $categories Portable categories.
	 * @param array<string, mixed>                    $state Import state, updated with newly created terms.
	 * @throws \RuntimeException When WordPress cannot create or assign categories.
	 */
	private function set_categories( int $post_id, array $categories, array &$state ): void {
		$term_ids = array();
		foreach ( $categories as $category ) {
			$term = get_term_by( 'slug', $category['slug'], 'wp_pattern_category' );
			if ( $term instanceof \WP_Term ) {
				$term_ids[] = (int) $term->term_id;
				continue;
			}
			$created = wp_insert_term( $category['name'], 'wp_pattern_category', array( 'slug' => $category['slug'] ) );
			if ( is_wp_error( $created ) || ! isset( $created['term_id'] ) ) {
				throw new \RuntimeException( 'WordPress could not create a portable pattern category.' );
			}
			$term_ids[]               = (int) $created['term_id'];
			$state['created_terms'][] = (int) $created['term_id'];
		}
		$result = wp_set_object_terms( $post_id, $term_ids, 'wp_pattern_category', false );
		if ( is_wp_error( $result ) ) {
			throw new \RuntimeException( 'WordPress could not assign portable pattern categories.' );
		}
	}

	/**
	 * Merges mapped workspace patterns into an export snapshot with three-way checks.
	 *
	 * @param array<string, mixed> $source Portable source snapshot, mutated in place.
	 * @throws \InvalidArgumentException When local and source pattern edits conflict.
	 */
	public function merge_export( array &$source ): void {
		$patterns = $source['patterns']['patterns'] ?? array();
		$index    = array();
		foreach ( $patterns as $position => $pattern ) {
			$index[ $pattern['id'] ] = $position;
		}
		$posts = get_posts(
			array(
				'post_type'              => 'wp_block',
				'post_status'            => 'publish',
				'posts_per_page'         => -1,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'update_post_meta_cache' => true,
				'no_found_rows'          => true,
			)
		);
		foreach ( $posts as $post ) {
			$id = get_post_meta( $post->ID, self::ID_META, true );
			if ( ! is_string( $id ) || ! wp_is_uuid( $id, 4 ) ) {
				continue; // Unlinked patterns are included only after explicit adoption or publication in a linked workspace.
			}
			$local      = $this->record_from_post( $post, $id );
			$baseline   = get_post_meta( $post->ID, self::BASELINE_META, true );
			$local_hash = $this->hash( $local );
			if ( ! isset( $index[ $id ] ) ) {
				if ( is_string( $baseline ) && '' !== $baseline ) {
					throw new \InvalidArgumentException( sprintf( 'Managed pattern "%s" was removed from source; export will not re-add it automatically.', $post->post_name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The slug is diagnostic context only.
				}
				$patterns[]   = $local;
				$index[ $id ] = count( $patterns ) - 1;
				continue;
			}
			$source_hash = $this->hash( $patterns[ $index[ $id ] ] );
			if ( ! is_string( $baseline ) || '' === $baseline ) {
				throw new \InvalidArgumentException( sprintf( 'Pattern "%s" exists in source without an import baseline.', $post->post_name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The slug is diagnostic context only.
			}
			if ( hash_equals( $baseline, $local_hash ) || hash_equals( $source_hash, $local_hash ) ) {
				continue;
			}
			if ( ! hash_equals( $baseline, $source_hash ) ) {
				throw new \InvalidArgumentException( sprintf( 'Portable pattern "%s" has conflicting source and workspace edits.', $post->post_name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The slug is diagnostic context only.
			}
			$patterns[ $index[ $id ] ] = $local;
		}
		if ( array() !== $patterns ) {
			$source['patterns'] = ( new PortablePatternDocument() )->validate(
				array(
					'formatVersion' => 1,
					'patterns'      => $patterns,
				)
			);
		}
	}

	/**
	 * Assigns a stable ID to a newly published pattern in a linked workspace.
	 *
	 * @param int $post_id Published wp_block post.
	 * @return string Stable pattern UUID.
	 * @throws \RuntimeException When ID metadata cannot be saved.
	 */
	public function assign_new_pattern_id( int $post_id ): string {
		$id = get_post_meta( $post_id, self::ID_META, true );
		if ( is_string( $id ) && wp_is_uuid( $id, 4 ) ) {
			$mapped_post = $this->find_by_source_id( $id );
			if ( $mapped_post instanceof \WP_Post && (int) $mapped_post->ID !== $post_id ) {
				throw new \RuntimeException( 'The portable pattern ID is already assigned to a different WordPress pattern.' );
			}
			return $id;
		}
		$id = wp_generate_uuid4();
		if ( ! add_post_meta( $post_id, self::ID_META, $id, true ) ) {
			$id = get_post_meta( $post_id, self::ID_META, true );
			if ( ! is_string( $id ) || ! wp_is_uuid( $id, 4 ) ) {
				throw new \RuntimeException( 'A portable pattern ID could not be assigned.' );
			}
		}
		return $id;
	}

	/**
	 * Explicitly adopts a group of published patterns after validating their references.
	 *
	 * @param int[] $post_ids WordPress pattern post IDs.
	 * @return array<string, int> Portable UUID to local pattern post ID map.
	 * @throws \InvalidArgumentException When a pattern or referenced pattern is not eligible for adoption.
	 * @throws \RuntimeException When an ID cannot be assigned.
	 * @throws \Throwable When a failed assignment requires cleanup before rethrowing.
	 */
	public function adopt_patterns( array $post_ids ): array {
		$post_ids = array_values( array_unique( array_map( 'intval', $post_ids ) ) );
		if ( array() === $post_ids || in_array( 0, $post_ids, true ) ) {
			throw new \InvalidArgumentException( 'Provide one or more valid pattern post IDs to adopt.' );
		}
		$selected = array();
		foreach ( $post_ids as $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post instanceof \WP_Post || 'wp_block' !== $post->post_type || 'publish' !== $post->post_status ) {
				throw new \InvalidArgumentException( 'Only published WordPress patterns can be adopted.' );
			}
			$existing_id = get_post_meta( $post_id, self::ID_META, true );
			if ( '' !== $existing_id && ( ! is_string( $existing_id ) || ! wp_is_uuid( $existing_id, 4 ) ) ) {
				throw new \RuntimeException( 'A selected pattern has an invalid stored portable ID.' );
			}
			$selected[ $post_id ] = $post;
		}

		$references = new PortablePatternReferences();
		foreach ( $selected as $post_id => $post ) {
			foreach ( $references->referenced_post_ids( $post->post_content ) as $referenced_id ) {
				if ( isset( $selected[ $referenced_id ] ) ) {
					continue;
				}
				$referenced_post = get_post( $referenced_id );
				$portable_id     = get_post_meta( $referenced_id, self::ID_META, true );
				if ( ! $referenced_post instanceof \WP_Post || 'wp_block' !== $referenced_post->post_type || 'publish' !== $referenced_post->post_status || ! is_string( $portable_id ) || ! wp_is_uuid( $portable_id, 4 ) ) {
					throw new \InvalidArgumentException( sprintf( 'Pattern #%1$d references pattern #%2$d, which must also be selected for adoption or already linked.', $post_id, $referenced_id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Numeric post IDs are diagnostic context only.
				}
				$mapped_post = $this->find_by_source_id( $portable_id );
				if ( ! $mapped_post instanceof \WP_Post || (int) $mapped_post->ID !== $referenced_id ) {
					throw new \InvalidArgumentException( 'A referenced pattern has an ambiguous or invalid portable mapping.' );
				}
			}
		}

		$previous_ids = array();
		$mapping      = array();
		try {
			foreach ( $selected as $post_id => $post ) {
				$previous_ids[ $post_id ] = get_post_meta( $post_id, self::ID_META, true );
				$id                       = $this->assign_new_pattern_id( (int) $post_id );
				$mapping[ $id ]           = (int) $post_id;
			}
		} catch ( \Throwable $exception ) {
			foreach ( $previous_ids as $post_id => $previous_id ) {
				if ( '' === $previous_id ) {
					delete_post_meta( (int) $post_id, self::ID_META );
				}
			}
			throw $exception;
		}
		return $mapping;
	}

	/**
	 * Finds one wp_block record with the stable source UUID.
	 *
	 * @param string $id Pattern UUID.
	 * @return \WP_Post|null Matching pattern.
	 * @throws \InvalidArgumentException When the mapping is ambiguous.
	 */
	private function find_by_source_id( string $id ): ?\WP_Post {
		$posts = get_posts(
			array(
				'post_type'      => 'wp_block',
				'post_status'    => 'any',
				'posts_per_page' => 2,
				'no_found_rows'  => true,
				'meta_key'       => self::ID_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Stable identity must be unique across wp_block records.
				'meta_value'     => $id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Exact UUID lookup prevents ambiguous source mappings.
			)
		);
		if ( 1 < count( $posts ) ) {
			throw new \InvalidArgumentException( 'A portable pattern ID maps to multiple WordPress records.' );
		}
		return isset( $posts[0] ) && $posts[0] instanceof \WP_Post ? $posts[0] : null;
	}

	/**
	 * Produces a portable pattern record from a linked database record.
	 *
	 * @param \WP_Post $post Pattern post.
	 * @param string   $id Stable source UUID.
	 * @return array<string, mixed> Portable pattern record.
	 * @throws \InvalidArgumentException When pattern categories cannot be read.
	 */
	private function record_from_post( \WP_Post $post, string $id ): array {
		$status = get_post_meta( $post->ID, self::STATUS_META, true );
		$record = array(
			'id'         => $id,
			'slug'       => $post->post_name,
			'title'      => $post->post_title,
			'syncStatus' => in_array( $status, array( 'unsynced', 'partial' ), true ) ? $status : 'synced',
			'content'    => ( new PortablePatternReferences() )->to_portable( ( new PortableMediaReferences() )->to_portable( $post->post_content ) ),
		);
		if ( '' !== $post->post_excerpt ) {
			$record['description'] = $post->post_excerpt;
		}
		$terms = wp_get_object_terms( $post->ID, 'wp_pattern_category', array( 'fields' => 'all' ) );
		if ( is_wp_error( $terms ) ) {
			throw new \InvalidArgumentException( 'Pattern categories could not be read for portable export.' );
		}
		if ( array() !== $terms ) {
			$record['categories'] = array_map(
				static fn( \WP_Term $term ): array => array(
					'slug' => $term->slug,
					'name' => $term->name,
				),
				$terms
			);
			usort( $record['categories'], static fn( array $left, array $right ): int => strcmp( $left['slug'], $right['slug'] ) );
		}
		return $record;
	}

	/**
	 * Chooses an import action using baseline/current/incoming pattern snapshots.
	 *
	 * @param mixed                     $baseline Last imported content hash.
	 * @param string                    $local Local content hash.
	 * @param string                    $incoming Incoming source hash.
	 * @param array<string, mixed>|null $current Current portable pattern.
	 * @param array<string, mixed>      $pattern Incoming pattern.
	 * @param int                       $post_id Existing local post ID.
	 * @return string Import action.
	 * @throws \InvalidArgumentException When edits conflict.
	 */
	private function action_for( mixed $baseline, string $local, string $incoming, ?array $current, array $pattern, int $post_id ): string {
		if ( ! is_string( $baseline ) || '' === $baseline ) {
			if ( null !== $current && hash_equals( $local, $incoming ) ) {
				return 'converged';
			}
			if ( 0 < $post_id ) {
				throw new \InvalidArgumentException( 'A local pattern exists without a source baseline and differs from the incoming pattern.' );
			}
			return 'apply';
		}
		if ( hash_equals( $baseline, $local ) ) {
			return hash_equals( $baseline, $incoming ) ? 'unchanged' : 'apply';
		}
		if ( hash_equals( $baseline, $incoming ) ) {
			return 'local-only';
		}
		if ( hash_equals( $local, $incoming ) ) {
			return 'converged';
		}
		throw new \InvalidArgumentException( sprintf( 'Portable pattern "%s" has conflicting local and source edits.', $pattern['slug'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validated pattern slug appears only in internal diagnostics.
	}

	/**
	 * Hashes all portable pattern fields in deterministic order.
	 *
	 * @param array<string, mixed> $pattern Portable pattern record.
	 * @return string SHA-256 hash.
	 */
	private function hash( array $pattern ): string {
		if ( function_exists( 'parse_blocks' ) && function_exists( 'serialize_blocks' ) ) {
			$pattern['content'] = serialize_blocks( parse_blocks( $pattern['content'] ) );
		}
		return hash( 'sha256', wp_json_encode( $pattern, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * Applies the WordPress sync-status metadata representation.
	 *
	 * @param int    $post_id Pattern post ID.
	 * @param string $status Portable sync status.
	 */
	private function set_sync_status( int $post_id, string $status ): void {
		if ( 'synced' === $status ) {
			delete_post_meta( $post_id, self::STATUS_META );
		} else {
			update_post_meta( $post_id, self::STATUS_META, $status );
		}
	}

	/**
	 * Restores or removes one metadata value.
	 *
	 * @param int    $post_id Pattern post ID.
	 * @param string $key Metadata key.
	 * @param bool   $exists Whether metadata existed before import.
	 * @param mixed  $value Previous metadata value.
	 */
	private function restore_meta( int $post_id, string $key, bool $exists, mixed $value ): void {
		if ( $exists ) {
			update_post_meta( $post_id, $key, $value );
		} else {
			delete_post_meta( $post_id, $key );
		}
	}
}
