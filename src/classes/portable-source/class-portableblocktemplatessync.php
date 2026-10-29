<?php
/**
 * Applies portable block template and template-part overrides to the active theme.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

/**
 * Synchronizes mapped core template posts with source baselines and rollback support.
 */
final class PortableBlockTemplatesSync {
	private const BASELINE_META = '_staticberg_source_template_baseline';

	/**
	 * Preflights all source template changes without installing a theme or writing posts.
	 *
	 * @param array<string, mixed>      $configuration Portable site configuration.
	 * @param array<string, mixed>|null $customizations Portable theme customization document.
	 * @return list<array{action: string, post_id: int, post_type: string, slug: string, markup: string, hash: string, baseline: mixed}> Import actions.
	 * @throws \InvalidArgumentException When the theme is inactive or a source edit conflicts.
	 */
	public function prepare( array $configuration, ?array $customizations ): array {
		if ( null === $customizations ) {
			return array();
		}
		$templates = $customizations['templates'] ?? array();
		$parts     = $customizations['parts'] ?? array();
		if ( array() === $templates && array() === $parts ) {
			return array();
		}
		if ( ! $this->matches_active_theme( $configuration['theme'] ?? array() ) ) {
			throw new \InvalidArgumentException( 'Portable templates target a theme that is not active; activate the theme explicitly before importing. Source imports never install themes.' );
		}
		$plan = array();
		foreach ( array(
			'templates' => 'wp_template',
			'parts'     => 'wp_template_part',
		) as $collection => $post_type ) {
			foreach ( $customizations[ $collection ] ?? array() as $slug => $markup ) {
				$post                     = $this->find_template( $post_type, $slug );
				$post_id                  = $post instanceof \WP_Post ? $post->ID : 0;
				$baseline                 = 0 < $post_id ? get_post_meta( $post_id, self::BASELINE_META, true ) : null;
				$current                  = '';
				$unmapped_local_reference = false;
				if ( $post instanceof \WP_Post ) {
					try {
						$current = ( new PortablePatternReferences() )->to_portable( $post->post_content );
					} catch ( \InvalidArgumentException $exception ) {
						// An unadopted local pattern is workspace-only; avoid treating it as a source conflict.
						$current                  = $post->post_content;
						$unmapped_local_reference = true;
					}
				}
				$hash   = hash( 'sha256', $markup );
				$action = $unmapped_local_reference ? 'local-only' : $this->action_for( $baseline, $current, $markup, $post_id );
				$plan[] = array(
					'action'    => $action,
					'post_id'   => $post_id,
					'post_type' => $post_type,
					'slug'      => $slug,
					'markup'    => $markup,
					'hash'      => $hash,
					'baseline'  => $baseline,
				);
			}
		}
		return $plan;
	}

	/**
	 * Captures existing records before applying a preflighted batch.
	 *
	 * @param list<array{action: string, post_id: int, post_type: string, slug: string, markup: string, hash: string, baseline: mixed}> $plan Import actions.
	 * @return array{created: list<int>, backups: array<int, array<string, mixed>>} Transaction state.
	 */
	public function capture( array $plan ): array {
		$state = array(
			'created' => array(),
			'backups' => array(),
		);
		foreach ( $plan as $item ) {
			if ( 0 === $item['post_id'] || isset( $state['backups'][ $item['post_id'] ] ) ) {
				continue;
			}
			$post = get_post( $item['post_id'] );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$state['backups'][ $post->ID ] = array(
				'post_content'    => $post->post_content,
				'post_title'      => $post->post_title,
				'baseline_exists' => metadata_exists( 'post', $post->ID, self::BASELINE_META ),
				'baseline'        => get_post_meta( $post->ID, self::BASELINE_META, true ),
			);
		}
		return $state;
	}

	/**
	 * Applies source markup and records new baselines.
	 *
	 * @param list<array{action: string, post_id: int, post_type: string, slug: string, markup: string, hash: string, baseline: mixed}> $plan Import actions.
	 * @param array{created: list<int>, backups: array<int, array<string, mixed>>}                                                      $state Transaction state.
	 * @throws \RuntimeException When WordPress cannot persist templates or terms.
	 */
	public function apply( array $plan, array &$state ): void {
		foreach ( $plan as $item ) {
			if ( in_array( $item['action'], array( 'unchanged', 'local-only' ), true ) ) {
				continue;
			}
			$post_id = $item['post_id'];
			if ( 'apply' === $item['action'] ) {
				if ( 0 === $post_id ) {
					$post_id = wp_insert_post(
						array(
							'post_content' => $item['markup'],
							'post_status'  => 'publish',
							'post_title'   => ucwords( str_replace( array( '-', '_' ), ' ', $item['slug'] ) ),
							'post_name'    => $item['slug'],
							'post_type'    => $item['post_type'],
						),
						true
					);
					if ( is_wp_error( $post_id ) || ! is_int( $post_id ) || $post_id < 1 ) {
						throw new \RuntimeException( 'WordPress could not create a portable block template.' );
					}
					$state['created'][] = $post_id;
					$stylesheet         = get_stylesheet();
					$theme_result       = wp_set_object_terms( $post_id, $stylesheet, 'wp_theme', false );
					if ( is_wp_error( $theme_result ) ) {
						throw new \RuntimeException( 'WordPress could not associate the template with the active theme.' );
					}
					if ( 'wp_template_part' === $item['post_type'] ) {
						$area_result = wp_set_object_terms( $post_id, 'uncategorized', 'wp_template_part_area', false );
						if ( is_wp_error( $area_result ) ) {
							throw new \RuntimeException( 'WordPress could not assign a template-part area.' );
						}
					}
				} else {
					$updated = wp_update_post(
						array(
							'ID'           => $post_id,
							'post_content' => $item['markup'],
						),
						true
					);
					if ( is_wp_error( $updated ) || (int) $updated !== $post_id ) {
						throw new \RuntimeException( 'WordPress could not update a portable block template.' );
					}
				}
			}
			update_post_meta( $post_id, self::BASELINE_META, $item['hash'] );
			if ( get_post_meta( $post_id, self::BASELINE_META, true ) !== $item['hash'] ) {
				throw new \RuntimeException( 'A portable block-template baseline could not be saved.' );
			}
		}
	}

	/**
	 * Resolves portable synced-pattern references after all pattern posts have IDs.
	 *
	 * @param list<array<string, mixed>> $plan Template import plan, updated in place.
	 * @param array<string, int>         $post_ids Pattern UUID to local post ID map.
	 */
	public function resolve_pattern_references( array &$plan, array $post_ids ): void {
		$references = new PortablePatternReferences();
		foreach ( $plan as &$item ) {
			$item['markup'] = $references->to_wordpress( $item['markup'], $post_ids );
		}
		unset( $item );
	}

	/**
	 * Rolls back newly created posts and restores updated template posts/baselines.
	 *
	 * @param array{created: list<int>, backups: array<int, array<string, mixed>>} $state Transaction state.
	 * @return bool Whether all template state was restored.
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
					'post_title'   => $backup['post_title'],
				),
				true
			);
			if ( is_wp_error( $updated ) || (int) $updated !== $post_id ) {
				$success = false;
			}
			if ( $backup['baseline_exists'] ) {
				update_post_meta( $post_id, self::BASELINE_META, $backup['baseline'] );
			} else {
				delete_post_meta( $post_id, self::BASELINE_META );
			}
		}
		return $success;
	}

	/**
	 * Computes three-way state for one theme-specific template.
	 *
	 * @param mixed  $baseline Previous imported markup digest.
	 * @param string $current Current database markup.
	 * @param string $incoming Source markup.
	 * @param int    $post_id Existing custom-post ID, or zero.
	 * @return string Import action.
	 * @throws \InvalidArgumentException When untracked or divergent local edits exist.
	 */
	private function action_for( mixed $baseline, string $current, string $incoming, int $post_id ): string {
		$incoming_hash = hash( 'sha256', $incoming );
		$current_hash  = hash( 'sha256', $current );
		if ( ! is_string( $baseline ) || '' === $baseline ) {
			if ( $current === $incoming ) {
				return 0 === $post_id ? 'unchanged' : 'converged';
			}
			if ( '' !== $current ) {
				throw new \InvalidArgumentException( 'A block template has unlinked local edits and differs from source.' );
			}
			return 'apply';
		}
		if ( hash_equals( $baseline, $current_hash ) ) {
			return hash_equals( $baseline, $incoming_hash ) ? 'unchanged' : 'apply';
		}
		if ( hash_equals( $baseline, $incoming_hash ) ) {
			return 'local-only';
		}
		if ( hash_equals( $current_hash, $incoming_hash ) ) {
			return 'converged';
		}
		throw new \InvalidArgumentException( 'Portable block templates have conflicting source and workspace edits.' );
	}

	/**
	 * Locates one custom template post for the active theme.
	 *
	 * @param string $post_type Core template post type.
	 * @param string $slug Portable template slug.
	 * @return \WP_Post|null Mapped custom template, if present.
	 * @throws \InvalidArgumentException When multiple records match the theme-scoped slug.
	 */
	private function find_template( string $post_type, string $slug ): ?\WP_Post {
		$posts = get_posts(
			array(
				'name'           => $slug,
				'post_type'      => $post_type,
				'post_status'    => array( 'publish', 'draft', 'private', 'auto-draft' ),
				'posts_per_page' => 2,
				'no_found_rows'  => true,
				'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Scope the lookup to the active theme so template IDs remain theme-local.
					array(
						'taxonomy' => 'wp_theme',
						'field'    => 'name',
						'terms'    => get_stylesheet(),
					),
				),
			)
		);
		if ( 1 < count( $posts ) ) {
			throw new \InvalidArgumentException( 'A portable template slug maps to multiple WordPress records.' );
		}
		return isset( $posts[0] ) && $posts[0] instanceof \WP_Post ? $posts[0] : null;
	}

	/**
	 * Confirms the declared theme is already active without installing source dependencies.
	 *
	 * @param array<string, mixed> $theme Source theme declaration.
	 * @return bool Whether this is the active stylesheet slug.
	 */
	private function matches_active_theme( array $theme ): bool {
		if ( isset( $theme['slug'] ) ) {
			return get_stylesheet() === $theme['slug'];
		}
		$requested = isset( $theme['path'] ) ? basename( $theme['path'] ) : '';
		if ( isset( $theme['repository'] ) ) {
			$requested = basename( rtrim( (string) wp_parse_url( $theme['repository'], PHP_URL_PATH ), '/' ) );
			// Strip the optional Git transport suffix before comparing the theme directory name.
			$requested = preg_replace( '/\.git$/', '', $requested );
		}
		if ( isset( $theme['subdirectory'] ) ) {
			$requested = basename( $theme['subdirectory'] );
		}
		return get_stylesheet() === $requested && '' !== $requested;
	}
}
