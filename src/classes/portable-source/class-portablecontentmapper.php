<?php
/**
 * Maps WordPress content references and fields to stable portable representations.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

/**
 * Provides shared identity and conflict-baseline behavior for content import and export.
 */
final class PortableContentMapper {
	/**
	 * Resolves a featured attachment to its portable media UUID.
	 *
	 * @param int $post_id WordPress post or page ID.
	 * @return string Portable media UUID, or an unmapped attachment sentinel.
	 */
	public static function featured_media_id( int $post_id ): string {
		$attachment_id = (int) get_post_thumbnail_id( $post_id );
		if ( 0 === $attachment_id ) {
			return '';
		}

		$portable_id = get_post_meta( $attachment_id, '_staticberg_source_media_id', true );
		return is_string( $portable_id ) && '' !== $portable_id ? $portable_id : 'unmapped:' . $attachment_id;
	}

	/**
	 * Resolves a WordPress page parent to its portable UUID.
	 *
	 * @param int $parent_id WordPress parent page ID.
	 * @return string Portable UUID, an unmapped-parent sentinel, or empty for a top-level page.
	 */
	public static function parent_id( int $parent_id ): string {
		if ( 0 === $parent_id ) {
			return '';
		}

		$portable_id = get_post_meta( $parent_id, '_staticberg_source_id', true );
		return is_string( $portable_id ) && wp_is_uuid( $portable_id, 4 ) ? $portable_id : 'unmapped:' . $parent_id;
	}

	/**
	 * Hashes normalized portable content fields for three-way conflict detection.
	 *
	 * @param array<string, mixed> $data Post fields to hash.
	 * @param string[]             $term_ids Portable category/tag IDs assigned to the content.
	 * @return string SHA-256 digest.
	 * @throws \RuntimeException When the normalized fields cannot be encoded.
	 */
	public static function content_hash( array $data, array $term_ids = array() ): string {
		// Portable pattern tokens make the baseline independent of site-local synced-pattern post IDs.
		if ( isset( $data['post_content'] ) && is_string( $data['post_content'] ) ) {
			$data['post_content'] = ( new PortablePatternReferences() )->to_portable( $data['post_content'] );
		}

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
}
