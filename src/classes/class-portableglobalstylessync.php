<?php
/**
 * Applies portable user global-style overrides to the active installed theme.
 *
 * @package Staticberg
 */

namespace Staticberg;

/**
 * Uses WordPress's per-theme global-style post with three-way conflict protection.
 */
final class PortableGlobalStylesSync {
	private const BASELINE_META = '_staticberg_source_global_styles_baseline';

	/**
	 * Preflights imported styles and rejects any theme that is not already active.
	 *
	 * @param array<string, mixed>      $configuration Portable site configuration.
	 * @param array<string, mixed>|null $customizations Portable customization payload.
	 * @return array{action: string, post_id: int, styles: array<string, mixed>, hash: string, baseline: mixed}|null Import plan.
	 * @throws \InvalidArgumentException When the theme differs or source data conflicts locally.
	 */
	public function prepare( array $configuration, ?array $customizations ): ?array {
		if ( null === $customizations ) {
			return null;
		}
		if ( array_diff( array_keys( $customizations ), array( 'globalStyles' ) ) ) {
			throw new \InvalidArgumentException( 'This importer currently supports global styles only; templates, parts, and navigation were not applied.' );
		}
		if ( ! isset( $customizations['globalStyles'] ) ) {
			return null;
		}
		if ( ! $this->matches_active_theme( $configuration['theme'] ?? array() ) ) {
			throw new \InvalidArgumentException( 'Portable theme customizations target a theme that is not active; install or activate the theme explicitly before importing. Source imports never install themes.' );
		}
		$styles = $customizations['globalStyles'];
		if ( array_diff( array_keys( $styles ), array( 'version', 'settings', 'styles' ) ) || ! isset( $styles['version'] ) || ! is_int( $styles['version'] ) ) {
			throw new \InvalidArgumentException( 'Portable global styles may contain only an integer version and optional settings/styles objects.' );
		}
		foreach ( array( 'settings', 'styles' ) as $field ) {
			if ( isset( $styles[ $field ] ) && ( ! is_array( $styles[ $field ] ) || array_is_list( $styles[ $field ] ) ) ) {
				throw new \InvalidArgumentException( sprintf( 'Portable global styles "%s" must be an object.', $field ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Field name is fixed by the accepted theme JSON shape.
			}
		}
		$stylesheet    = get_stylesheet();
		$post          = $this->find_styles_post();
		$post_id       = $post instanceof \WP_Post ? $post->ID : 0;
		$baseline      = $post_id > 0 ? get_post_meta( $post_id, self::BASELINE_META, true ) : null;
		$current       = $post instanceof \WP_Post ? $this->decode_styles( $post->post_content ) : array( 'version' => $styles['version'] );
		$incoming_hash = $this->hash( $styles );
		$current_hash  = $this->hash( $current );
		if ( ! is_string( $baseline ) || '' === $baseline ) {
			if ( $incoming_hash === $current_hash ) {
				if ( 0 === $post_id ) {
					return array(
						'action'   => 'empty',
						'post_id'  => 0,
						'styles'   => $styles,
						'hash'     => $incoming_hash,
						'baseline' => $baseline,
					);
				}
				return array(
					'action'   => 'converged',
					'post_id'  => $post_id,
					'styles'   => $styles,
					'hash'     => $incoming_hash,
					'baseline' => $baseline,
				);
			}
			if ( array( 'version' => $styles['version'] ) !== $current ) {
				throw new \InvalidArgumentException( 'The active theme already has unlinked global-style edits; refusing to replace them.' );
			}
			return array(
				'action'   => 'apply',
				'post_id'  => $post_id,
				'styles'   => $styles,
				'hash'     => $incoming_hash,
				'baseline' => $baseline,
			);
		}
		if ( hash_equals( $baseline, $current_hash ) ) {
			$action = hash_equals( $baseline, $incoming_hash ) ? 'unchanged' : 'apply';
		} elseif ( hash_equals( $baseline, $incoming_hash ) ) {
			$action = 'local-only';
		} elseif ( hash_equals( $current_hash, $incoming_hash ) ) {
			$action = 'converged';
		} else {
			throw new \InvalidArgumentException( 'Portable global styles have conflicting source and workspace edits.' );
		}
		return array(
			'action'   => $action,
			'post_id'  => $post_id,
			'styles'   => $styles,
			'hash'     => $incoming_hash,
			'baseline' => $baseline,
		);
	}

	/**
	 * Captures state needed to roll back a global-style post.
	 *
	 * @param array{action: string, post_id: int, styles: array<string, mixed>, hash: string, baseline: mixed}|null $plan Import plan.
	 * @return array<string, mixed>|null Rollback state.
	 */
	public function capture( ?array $plan ): ?array {
		if ( null === $plan || 0 === $plan['post_id'] ) {
			return null;
		}
		$post = get_post( $plan['post_id'] );
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}
		return array(
			'post_id'         => $post->ID,
			'post_content'    => $post->post_content,
			'post_title'      => $post->post_title,
			'baseline'        => get_post_meta( $post->ID, self::BASELINE_META, true ),
			'baseline_exists' => metadata_exists( 'post', $post->ID, self::BASELINE_META ),
		);
	}

	/**
	 * Applies imported overrides and records the new portable baseline.
	 *
	 * @param array{action: string, post_id: int, styles: array<string, mixed>, hash: string, baseline: mixed}|null $plan Import plan.
	 * @param int                                                                                                   $created_post_id Set to the new post ID immediately after creation for rollback.
	 * @throws \RuntimeException When WordPress cannot persist the global-style data.
	 */
	public function apply( ?array $plan, int &$created_post_id ): void {
		$created_post_id = 0;
		if ( null === $plan || in_array( $plan['action'], array( 'empty', 'unchanged', 'local-only' ), true ) ) {
			return;
		}
		if ( 'apply' === $plan['action'] ) {
			$stylesheet                            = get_stylesheet();
			$post_id                               = $plan['post_id'];
			$config                                = $plan['styles'];
			$config['isGlobalStylesUserThemeJSON'] = true;
			$json                                  = wp_json_encode( $config, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP );
			if ( ! is_string( $json ) ) {
				throw new \RuntimeException( 'Portable global styles could not be encoded.' );
			}
			if ( 0 === $post_id ) {
				$post_id = wp_insert_post(
					array(
						'post_content' => $json,
						'post_status'  => 'publish',
						'post_title'   => 'Custom Styles',
						'post_type'    => 'wp_global_styles',
						'post_name'    => 'wp-global-styles-' . rawurlencode( $stylesheet ),
					),
					true
				);
				if ( is_wp_error( $post_id ) || ! is_int( $post_id ) || $post_id < 1 ) {
					throw new \RuntimeException( 'WordPress could not create the portable global-style record.' );
				}
				$created_post_id = $post_id;
				$theme_term      = wp_set_object_terms( $post_id, $stylesheet, 'wp_theme', false );
				if ( is_wp_error( $theme_term ) ) {
					throw new \RuntimeException( 'WordPress could not associate the global-style record with the active theme.' );
				}
			} else {
				$updated = wp_update_post(
					array(
						'ID'           => $post_id,
						'post_content' => $json,
					),
					true
				);
				if ( is_wp_error( $updated ) || (int) $updated !== $post_id ) {
					throw new \RuntimeException( 'WordPress could not update the portable global-style record.' );
				}
			}
		}
		$post_id = $plan['post_id'];
		if ( 0 === $post_id ) {
			$post    = $this->find_styles_post();
			$post_id = $post instanceof \WP_Post ? $post->ID : 0;
		}
		if ( 0 === $post_id ) {
			throw new \RuntimeException( 'The portable global-style record could not be resolved after applying it.' );
		}
		update_post_meta( $post_id, self::BASELINE_META, $plan['hash'] );
		if ( get_post_meta( $post_id, self::BASELINE_META, true ) !== $plan['hash'] ) {
			throw new \RuntimeException( 'The portable global-style baseline could not be saved.' );
		}
	}

	/**
	 * Restores the original global-style record after a failed import.
	 *
	 * @param array<string, mixed>|null $backup Captured state.
	 * @param int                       $created_post_id Post created by the import, or zero.
	 * @return bool Whether rollback completed.
	 */
	public function rollback( ?array $backup, int $created_post_id = 0 ): bool {
		if ( 0 < $created_post_id ) {
			return false !== wp_delete_post( $created_post_id, true );
		}
		if ( null === $backup ) {
			return true;
		}
		$updated = wp_update_post(
			array(
				'ID'           => $backup['post_id'],
				'post_content' => $backup['post_content'],
				'post_title'   => $backup['post_title'],
			),
			true
		);
		if ( is_wp_error( $updated ) || (int) $updated !== $backup['post_id'] ) {
			return false;
		}
		if ( $backup['baseline_exists'] ) {
			update_post_meta( $backup['post_id'], self::BASELINE_META, $backup['baseline'] );
		} else {
			delete_post_meta( $backup['post_id'], self::BASELINE_META );
		}
		return true;
	}

	/**
	 * Locates WordPress's global-style post for a theme.
	 *
	 * @return \WP_Post|null Matching post.
	 */
	private function find_styles_post(): ?\WP_Post {
		$config  = \WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme(), false, array( 'publish', 'draft', 'private' ) );
		$post_id = $config['ID'] ?? 0;
		$post    = get_post( (int) $post_id );
		return $post instanceof \WP_Post ? $post : null;
	}

	/**
	 * Decodes persisted WordPress global styles.
	 *
	 * @param string $content Encoded post content.
	 * @return array<string, mixed> Normalized config.
	 * @throws \InvalidArgumentException When stored content is malformed.
	 */
	private function decode_styles( string $content ): array {
		$decoded = json_decode( $content, true );
		if ( ! is_array( $decoded ) || empty( $decoded['isGlobalStylesUserThemeJSON'] ) ) {
			throw new \InvalidArgumentException( 'The active theme global-style record is malformed or not user-owned.' );
		}
		unset( $decoded['isGlobalStylesUserThemeJSON'] );
		return $decoded;
	}

	/**
	 * Confirms the requested theme is already the active theme; this sync never installs dependencies.
	 *
	 * @param array<string, mixed> $theme Source theme declaration.
	 * @return bool Whether the declaration resolves to the active stylesheet slug.
	 */
	private function matches_active_theme( array $theme ): bool {
		if ( isset( $theme['slug'] ) ) {
			return get_stylesheet() === $theme['slug'];
		}
		$requested = isset( $theme['path'] ) ? basename( $theme['path'] ) : '';
		if ( isset( $theme['repository'] ) ) {
			$requested = basename( rtrim( (string) wp_parse_url( $theme['repository'], PHP_URL_PATH ), '/' ) );
			$requested = preg_replace( '/\.git$/', '', $requested );
		}
		if ( isset( $theme['subdirectory'] ) ) {
			$requested = basename( $theme['subdirectory'] );
		}
		return get_stylesheet() === $requested && '' !== $requested;
	}

	/**
	 * Hashes normalized JSON with recursively sorted object keys.
	 *
	 * @param array<string, mixed> $styles Theme style data.
	 * @return string SHA-256 digest.
	 */
	private function hash( array $styles ): string {
		$normalized = $this->sort_recursive( $styles );
		return hash( 'sha256', (string) wp_json_encode( $normalized ) );
	}

	/**
	 * Sorts object-like arrays while retaining list order.
	 *
	 * @param array<mixed> $value Candidate JSON array.
	 * @return array<mixed> Recursively normalized data.
	 */
	private function sort_recursive( array $value ): array {
		if ( ! array_is_list( $value ) ) {
			ksort( $value, SORT_STRING );
		}
		foreach ( $value as $key => $child ) {
			if ( is_array( $child ) ) {
				$value[ $key ] = $this->sort_recursive( $child );
			}
		}
		return $value;
	}
}
