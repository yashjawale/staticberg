<?php
/**
 * Exports linked WordPress theme customizations into a source snapshot.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

/**
 * Merges imported Site Editor customizations using their per-record source baselines.
 */
final class PortableThemeCustomizationsExporter {
	private const GLOBAL_BASELINE_META   = '_staticberg_source_global_styles_baseline';
	private const TEMPLATE_BASELINE_META = '_staticberg_source_template_baseline';

	/**
	 * Merges source-linked global styles, templates, and parts from the active theme.
	 *
	 * @param array<string, mixed> $source Portable source snapshot, updated in place.
	 * @throws \InvalidArgumentException When a local customization diverges from source.
	 */
	public function merge( array &$source ): void {
		if ( ! isset( $source['themeCustomizations'] ) ) {
			$source['themeCustomizations'] = array();
		}
		$this->merge_global_styles( $source['themeCustomizations'] );
		$this->merge_templates( $source['themeCustomizations'] );
		( new PortableNavigationSync() )->merge_export( $source['themeCustomizations'] );
		$source['themeCustomizations'] = ( new PortableThemeCustomizations() )->validate( $source['themeCustomizations'] );
		if ( array() === $source['themeCustomizations'] ) {
			unset( $source['themeCustomizations'] );
		}
	}

	/**
	 * Merges the active theme's source-linked user global styles.
	 *
	 * @param array<string, mixed> $customizations Mutable customization snapshot.
	 * @throws \InvalidArgumentException When local and source edits conflict.
	 */
	private function merge_global_styles( array &$customizations ): void {
		$config = \WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme(), false, array( 'publish', 'draft', 'private' ) );
		$post   = get_post( (int) ( $config['ID'] ?? 0 ) );
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$baseline = get_post_meta( $post->ID, self::GLOBAL_BASELINE_META, true );
		if ( ! is_string( $baseline ) || '' === $baseline || ! isset( $customizations['globalStyles'] ) ) {
			return; // Unlinked Site Editor work is never adopted implicitly.
		}
		$current = json_decode( $post->post_content, true );
		if ( ! is_array( $current ) || empty( $current['isGlobalStylesUserThemeJSON'] ) ) {
			throw new \InvalidArgumentException( 'The active theme global-style record is malformed; source export was not written.' );
		}
		unset( $current['isGlobalStylesUserThemeJSON'] );
		$source_styles = $customizations['globalStyles'];
		$source_hash   = $this->hash_json( $source_styles );
		$current_hash  = $this->hash_json( $current );
		if ( hash_equals( $baseline, $current_hash ) || hash_equals( $source_hash, $current_hash ) ) {
			return;
		}
		if ( ! hash_equals( $baseline, $source_hash ) ) {
			throw new \InvalidArgumentException( 'Portable global styles have conflicting source and workspace edits.' );
		}
		$customizations['globalStyles'] = $current;
	}

	/**
	 * Merges all source-linked active-theme templates and template parts.
	 *
	 * @param array<string, mixed> $customizations Mutable customization snapshot.
	 * @throws \InvalidArgumentException When local and source edits conflict or a source record disappeared.
	 */
	private function merge_templates( array &$customizations ): void {
		foreach ( array(
			'wp_template'      => 'templates',
			'wp_template_part' => 'parts',
		) as $post_type => $collection ) {
			$posts = get_posts(
				array(
					'post_type'              => $post_type,
					'post_status'            => array( 'publish', 'draft', 'private', 'auto-draft' ),
					'posts_per_page'         => -1,
					'update_post_meta_cache' => true,
					'no_found_rows'          => true,
				)
			);
			foreach ( $posts as $post ) {
				$terms = wp_get_object_terms( $post->ID, 'wp_theme', array( 'fields' => 'names' ) );
				if ( is_wp_error( $terms ) || ! in_array( get_stylesheet(), $terms, true ) ) {
					continue;
				}
				$baseline = get_post_meta( $post->ID, self::TEMPLATE_BASELINE_META, true );
				if ( ! is_string( $baseline ) || '' === $baseline ) {
					continue; // Site Editor templates require explicit import/source linkage before export.
				}
				if ( ! isset( $customizations[ $collection ][ $post->post_name ] ) ) {
					continue; // Do not adopt customizations from another linked source or re-add source-removed templates.
				}
				$source_markup = $customizations[ $collection ][ $post->post_name ];
				$source_hash   = hash( 'sha256', $source_markup );
				try {
					$current_markup = ( new PortablePatternReferences() )->to_portable( $post->post_content );
				} catch ( \InvalidArgumentException $exception ) {
					continue; // Keep unadopted local pattern references out of the portable source.
				}
				$current_hash = hash( 'sha256', $current_markup );
				if ( hash_equals( $baseline, $current_hash ) || hash_equals( $source_hash, $current_hash ) ) {
					continue;
				}
				if ( ! hash_equals( $baseline, $source_hash ) ) {
					throw new \InvalidArgumentException( 'Portable block templates have conflicting source and workspace edits.' );
				}
				$customizations[ $collection ][ $post->post_name ] = $current_markup;
			}
		}
	}

	/**
	 * Hashes canonicalized JSON data with object keys sorted recursively.
	 *
	 * @param array<string, mixed> $value JSON object.
	 * @return string SHA-256 digest.
	 */
	private function hash_json( array $value ): string {
		$normalized = $this->sort_recursive( $value );
		return hash( 'sha256', (string) wp_json_encode( $normalized ) );
	}

	/**
	 * Sorts object-like arrays while retaining list order.
	 *
	 * @param array<mixed> $value JSON value.
	 * @return array<mixed> Normalized value.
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
