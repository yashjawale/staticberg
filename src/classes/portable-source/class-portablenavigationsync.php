<?php
/**
 * Synchronizes portable navigation menu records with WordPress.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

/**
 * Uses stable UUID metadata and three-way baselines for wp_navigation posts.
 */
final class PortableNavigationSync {
	private const ID_META       = '_staticberg_source_navigation_id';
	private const BASELINE_META = '_staticberg_source_navigation_baseline';

	/**
	 * Preflights source navigation changes before any WordPress writes.
	 *
	 * @param array<string, mixed>|null $customizations Portable customizations.
	 * @param array<string, true>       $source_page_ids Stable IDs declared by portable pages.
	 * @return list<array<string, mixed>> Navigation import plan.
	 * @throws \InvalidArgumentException When a local menu conflicts with source.
	 */
	public function prepare( ?array $customizations, array $source_page_ids = array() ): array {
		$menus = $customizations['navigation']['menus'] ?? array();
		$plan  = array();
		foreach ( $menus as $menu ) {
			$this->validate_page_references( $menu['content'], $source_page_ids );
			$post    = $this->find_by_id( $menu['id'] );
			$post_id = $post instanceof \WP_Post ? $post->ID : 0;
			if ( 0 === $post_id ) {
				$slug_matches = get_posts(
					array(
						'name'           => $menu['slug'],
						'post_type'      => 'wp_navigation',
						'post_status'    => array( 'publish', 'draft', 'private' ),
						'posts_per_page' => 1,
						'fields'         => 'ids',
						'no_found_rows'  => true,
					)
				);
				if ( ! empty( $slug_matches ) ) {
					throw new \InvalidArgumentException( sprintf( 'The navigation slug "%s" is already used by an unrelated WordPress menu.', $menu['slug'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Slug is validated and used only for diagnostics.
				}
			}
			$baseline               = 0 < $post_id ? get_post_meta( $post_id, self::BASELINE_META, true ) : null;
			$has_unmapped_reference = false;
			try {
				$current_content = $post instanceof \WP_Post ? $this->to_portable_content( $post->post_content ) : '';
			} catch ( \InvalidArgumentException $exception ) {
				$current_content        = $post->post_content;
				$has_unmapped_reference = true;
			}
			$current  = $post instanceof \WP_Post ? $this->hash_data( $post->post_name, $post->post_title, $current_content ) : $this->hash_data( '', '', '' );
			$incoming = $this->hash_data( $menu['slug'], $menu['title'], $this->to_portable_content( $menu['content'] ) );
			$action   = $has_unmapped_reference ? 'local-only' : $this->compare( $baseline, $current, $incoming );
			$plan[]   = array(
				'action'   => $action,
				'post_id'  => $post_id,
				'menu'     => $menu,
				'baseline' => $baseline,
				'hash'     => $incoming,
			);
		}
		return $plan;
	}

	/**
	 * Captures mapped posts and new IDs for transactional rollback.
	 *
	 * @param list<array<string, mixed>> $plan Import plan.
	 * @return array{created: list<int>, backups: array<int, array<string, mixed>>} Rollback state.
	 */
	public function capture( array $plan ): array {
		$state = array(
			'created' => array(),
			'backups' => array(),
		);
		foreach ( $plan as $item ) {
			$post = get_post( $item['post_id'] );
			if ( ! $post instanceof \WP_Post || isset( $state['backups'][ $post->ID ] ) ) {
				continue;
			}
			$state['backups'][ $post->ID ] = array(
				'post_name'       => $post->post_name,
				'post_title'      => $post->post_title,
				'post_content'    => $post->post_content,
				'id_exists'       => metadata_exists( 'post', $post->ID, self::ID_META ),
				'id'              => get_post_meta( $post->ID, self::ID_META, true ),
				'baseline_exists' => metadata_exists( 'post', $post->ID, self::BASELINE_META ),
				'baseline'        => get_post_meta( $post->ID, self::BASELINE_META, true ),
			);
		}
		return $state;
	}

	/**
	 * Applies source menus and records IDs/baselines.
	 *
	 * @param list<array<string, mixed>>                                           $plan Import plan.
	 * @param array{created: list<int>, backups: array<int, array<string, mixed>>} $state Rollback state.
	 * @throws \RuntimeException When WordPress cannot persist a menu.
	 */
	public function apply( array $plan, array &$state ): void {
		foreach ( $plan as $item ) {
			if ( in_array( $item['action'], array( 'unchanged', 'local-only' ), true ) ) {
				continue;
			}
			$menu    = $item['menu'];
			$post_id = $item['post_id'];
			if ( 'apply' === $item['action'] ) {
				$data = array(
					'post_content' => $this->to_wordpress_content( $menu['content'] ),
					'post_name'    => $menu['slug'],
					'post_status'  => 'publish',
					'post_title'   => $menu['title'],
					'post_type'    => 'wp_navigation',
				);
				if ( 0 < $post_id ) {
					$data['ID'] = $post_id;
					$post_id    = wp_update_post( wp_slash( $data ), true );
				} else {
					$post_id = wp_insert_post( wp_slash( $data ), true );
					if ( is_int( $post_id ) && 0 < $post_id ) {
						$state['created'][] = $post_id;
					}
				}
				if ( is_wp_error( $post_id ) || ! is_int( $post_id ) || 0 >= $post_id ) {
					throw new \RuntimeException( 'WordPress could not apply a portable navigation menu.' );
				}
				update_post_meta( $post_id, self::ID_META, $menu['id'] );
			}
			update_post_meta( $post_id, self::BASELINE_META, $item['hash'] );
			if ( get_post_meta( $post_id, self::BASELINE_META, true ) !== $item['hash'] || ( 'apply' === $item['action'] && get_post_meta( $post_id, self::ID_META, true ) !== $menu['id'] ) ) {
				throw new \RuntimeException( 'Portable navigation identity or baseline could not be saved.' );
			}
		}
	}

	/**
	 * Resolves portable synced-pattern references after all pattern posts have IDs.
	 *
	 * @param list<array<string, mixed>> $plan Navigation import plan, updated in place.
	 * @param array<string, int>         $post_ids Pattern UUID to local post ID map.
	 */
	public function resolve_pattern_references( array &$plan, array $post_ids ): void {
		$references = new PortablePatternReferences();
		foreach ( $plan as &$item ) {
			$item['menu']['content'] = $references->to_wordpress( $item['menu']['content'], $post_ids );
		}
		unset( $item );
	}

	/**
	 * Restores previous navigation records and deletes newly created menus.
	 *
	 * @param array{created: list<int>, backups: array<int, array<string, mixed>>} $state Rollback state.
	 * @return bool Whether rollback succeeded.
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
					'post_name'    => $backup['post_name'],
					'post_title'   => $backup['post_title'],
					'post_content' => wp_slash( $backup['post_content'] ),
				),
				true
			);
			if ( is_wp_error( $updated ) || (int) $updated !== $post_id ) {
				$success = false;
			}
			$this->restore_meta( $post_id, self::ID_META, $backup['id_exists'], $backup['id'] );
			$this->restore_meta( $post_id, self::BASELINE_META, $backup['baseline_exists'], $backup['baseline'] );
		}
		return $success;
	}

	/**
	 * Merges source-linked navigation edits and adopts newly authored menus into the output snapshot.
	 *
	 * @param array<string, mixed> $customizations Mutable source customizations.
	 * @throws \InvalidArgumentException When a source and workspace menu diverge.
	 */
	public function merge_export( array &$customizations ): void {
		$navigation   = $customizations['navigation'] ?? array(
			'formatVersion' => 1,
			'menus'         => array(),
		);
		$source_by_id = array();
		foreach ( $navigation['menus'] as $index => $menu ) {
			$source_by_id[ $menu['id'] ] = $index;
		}
		$posts = get_posts(
			array(
				'post_type'              => 'wp_navigation',
				'post_status'            => array( 'publish', 'draft', 'private' ),
				'posts_per_page'         => -1,
				'update_post_meta_cache' => true,
				'no_found_rows'          => true,
			)
		);
		foreach ( $posts as $post ) {
			$portable_id = get_post_meta( $post->ID, self::ID_META, true );
			if ( ! is_string( $portable_id ) || ! wp_is_uuid( $portable_id, 4 ) ) {
				continue; // Existing navigation requires explicit linkage before source export.
			}
			try {
				$local_content = $this->to_portable_content( $post->post_content );
			} catch ( \InvalidArgumentException $exception ) {
				continue; // An unadopted local pattern makes this menu workspace-only.
			}
			$local = array(
				'id'      => $portable_id,
				'slug'    => $post->post_name,
				'title'   => $post->post_title,
				'content' => $local_content,
			);
			if ( ! isset( $source_by_id[ $portable_id ] ) ) {
				if ( '' !== get_post_meta( $post->ID, self::BASELINE_META, true ) ) {
					continue; // A removed source menu is not re-added automatically.
				}
				$navigation['menus'][]        = $local;
				$source_by_id[ $portable_id ] = count( $navigation['menus'] ) - 1;
				continue;
			}
			$index       = $source_by_id[ $portable_id ];
			$baseline    = get_post_meta( $post->ID, self::BASELINE_META, true );
			$source_menu = $navigation['menus'][ $index ];
			$local_hash  = $this->hash_data( $local['slug'], $local['title'], $local['content'] );
			$source_hash = $this->hash_data( $source_menu['slug'], $source_menu['title'], $this->to_portable_content( $source_menu['content'] ) );
			if ( ! is_string( $baseline ) || '' === $baseline ) {
				if ( hash_equals( $local_hash, $source_hash ) ) {
					continue;
				}
				throw new \InvalidArgumentException( 'A mapped WordPress navigation menu has no safe source baseline.' );
			}
			if ( hash_equals( $baseline, $local_hash ) || hash_equals( $source_hash, $local_hash ) ) {
				continue;
			}
			if ( ! hash_equals( $baseline, $source_hash ) ) {
				throw new \InvalidArgumentException( 'Portable navigation menus have conflicting source and workspace edits.' );
			}
			$navigation['menus'][ $index ] = $local;
		}
		if ( array() !== $navigation['menus'] || isset( $customizations['navigation'] ) ) {
			$customizations['navigation'] = $navigation;
		}
	}

	/**
	 * Compares incoming/current/baseline navigation state.
	 *
	 * @param mixed  $baseline Prior common source hash.
	 * @param string $current Current WordPress hash.
	 * @param string $incoming Portable source hash.
	 * @return string Action.
	 * @throws \InvalidArgumentException When the source and workspace diverge.
	 */
	private function compare( mixed $baseline, string $current, string $incoming ): string {
		if ( ! is_string( $baseline ) || '' === $baseline ) {
			if ( hash_equals( $current, $incoming ) ) {
				return 'converged';
			}
			if ( hash_equals( $current, $this->hash_data( '', '', '' ) ) ) {
				return 'apply';
			}
			throw new \InvalidArgumentException( 'An unlinked WordPress navigation menu differs from source.' );
		}
		if ( hash_equals( $baseline, $current ) ) {
			return hash_equals( $baseline, $incoming ) ? 'unchanged' : 'apply';
		}
		if ( hash_equals( $baseline, $incoming ) ) {
			return 'local-only';
		}
		if ( hash_equals( $current, $incoming ) ) {
			return 'converged';
		}
		throw new \InvalidArgumentException( 'Portable navigation menus have conflicting source and workspace edits.' );
	}

	/**
	 * Finds a menu by its stable source UUID.
	 *
	 * @param string $portable_id Portable navigation UUID.
	 * @return \WP_Post|null Matching menu.
	 * @throws \InvalidArgumentException When the source mapping is duplicated.
	 */
	private function find_by_id( string $portable_id ): ?\WP_Post {
		$posts = get_posts(
			array(
				'post_type'      => 'wp_navigation',
				'post_status'    => array( 'publish', 'draft', 'private' ),
				'posts_per_page' => 2,
				'meta_key'       => self::ID_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Stable navigation IDs are the mapping contract.
				'meta_value'     => $portable_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Stable navigation IDs are the mapping contract.
			)
		);
		if ( 1 < count( $posts ) ) {
			throw new \InvalidArgumentException( 'A portable navigation ID maps to multiple WordPress menus.' );
		}
		return $posts[0] ?? null;
	}

	/**
	 * Hashes a navigation record's portable fields.
	 *
	 * @param string $slug Menu slug.
	 * @param string $title Menu title.
	 * @param string $content Gutenberg navigation blocks.
	 * @return string SHA-256 digest.
	 */
	private function hash_data( string $slug, string $title, string $content ): string {
		return hash(
			'sha256',
			(string) wp_json_encode(
				array(
					'slug'    => $slug,
					'title'   => $title,
					'content' => $content,
				)
			)
		);
	}

	/**
	 * Restores one post-meta value to its original existence and content.
	 *
	 * @param int    $post_id Menu post ID.
	 * @param string $key Metadata key.
	 * @param bool   $exists Whether the key existed before import.
	 * @param mixed  $value Original value.
	 */
	private function restore_meta( int $post_id, string $key, bool $exists, mixed $value ): void {
		if ( $exists ) {
			update_post_meta( $post_id, $key, $value );
		} else {
			delete_post_meta( $post_id, $key );
		}
	}

	/**
	 * Rejects portable page tokens that do not resolve to source pages.
	 *
	 * @param string              $content Navigation block markup.
	 * @param array<string, true> $source_page_ids Stable page IDs declared by the source.
	 * @throws \InvalidArgumentException When a token is malformed or dangling.
	 */
	private function validate_page_references( string $content, array $source_page_ids ): void {
		// Extract portable page tokens from navigation URLs for source-membership validation.
		preg_match_all( '#staticberg-content://([^"\\s]+)#i', $content, $matches );
		foreach ( $matches[1] as $portable_id ) {
			if ( ! wp_is_uuid( $portable_id, 4 ) || ! isset( $source_page_ids[ $portable_id ] ) ) {
				throw new \InvalidArgumentException( 'A navigation menu references an undeclared portable page ID.' );
			}
		}
	}

	/**
	 * Rewrites navigation-link IDs from portable UUID tokens to local WordPress IDs.
	 *
	 * @param string $content Portable navigation markup.
	 * @return string WordPress navigation markup.
	 * @throws \InvalidArgumentException When a referenced page is not mapped.
	 */
	private function to_wordpress_content( string $content ): string {
		$portable = $this->rewrite_navigation_link_attributes(
			$content,
			static function ( array $attributes ): array {
				$id = $attributes['id'] ?? null;
				if ( ! is_string( $id ) || ! str_starts_with( $id, 'staticberg-content://' ) ) {
					return $attributes;
				}
				$post_id = ( new PortableIdMapper() )->find_post_id( substr( $id, strlen( 'staticberg-content://' ) ) );
				if ( 0 === $post_id ) {
					throw new \InvalidArgumentException( 'A navigation page reference has no WordPress mapping.' );
				}
				$attributes['id'] = $post_id;
				return $attributes;
			}
		);
		return $portable;
	}

	/**
	 * Rewrites mapped WordPress navigation-link IDs to stable portable page UUID tokens.
	 *
	 * @param string $content WordPress navigation markup.
	 * @return string Portable navigation markup.
	 */
	private function to_portable_content( string $content ): string {
		$portable = $this->rewrite_navigation_link_attributes(
			$content,
			static function ( array $attributes ): array {
				$id = $attributes['id'] ?? null;
				if ( ! is_int( $id ) && ! ( is_string( $id ) && ctype_digit( $id ) ) ) {
					return $attributes;
				}
				$portable_id = get_post_meta( (int) $id, '_staticberg_source_id', true );
				if ( is_string( $portable_id ) && wp_is_uuid( $portable_id, 4 ) ) {
					$attributes['id'] = 'staticberg-content://' . $portable_id;
				}
				return $attributes;
			}
		);
		return ( new PortableSiteUrlReferences() )->to_portable( $portable );
	}

	/**
	 * Transforms serialized attributes only on navigation-link block delimiters.
	 *
	 * @param string   $content Navigation markup.
	 * @param callable $transform Attribute transformer.
	 * @return string Rewritten navigation markup.
	 */
	private function rewrite_navigation_link_attributes( string $content, callable $transform ): string {
		$transform_blocks = static function ( array $blocks ) use ( &$transform_blocks, $transform ): array {
			foreach ( $blocks as &$block ) {
				if ( 'core/navigation-link' === ( $block['blockName'] ?? '' ) && is_array( $block['attrs'] ?? null ) ) {
					$block['attrs'] = $transform( $block['attrs'] );
				}
				if ( ! empty( $block['innerBlocks'] ) ) {
					$block['innerBlocks'] = $transform_blocks( $block['innerBlocks'] );
				}
			}
			unset( $block );
			return $blocks;
		};
		return serialize_blocks( $transform_blocks( parse_blocks( $content ) ) );
	}
}
