<?php
/**
 * Maps WordPress posts and pages to stable portable source identifiers.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

/**
 * Keeps portable IDs in site-local post metadata, never in exported content as database IDs.
 */
final class PortableIdMapper {
	/**
	 * Post-meta key used for source IDs on pages and posts.
	 *
	 * @var string
	 */
	private const META_KEY = '_staticberg_source_id';

	/**
	 * Explicit per-content opt-out from automatic source export.
	 *
	 * @var string
	 */
	private const EXCLUDED_META_KEY = '_staticberg_source_excluded';

	/**
	 * Returns an existing portable ID or assigns a UUID to a published page/post.
	 *
	 * @param int $post_id WordPress post ID.
	 * @return string Stable UUID for the portable record.
	 * @throws \InvalidArgumentException When the item is not an eligible published page/post.
	 * @throws \RuntimeException When metadata cannot be saved or the ID is ambiguous.
	 */
	public function get_or_create( int $post_id ): string {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, array( 'post', 'page' ), true ) || 'publish' !== $post->post_status ) {
			throw new \InvalidArgumentException( 'Portable IDs can only be assigned to published posts and pages.' );
		}

		$existing_id = get_post_meta( $post_id, self::META_KEY, true );
		if ( '' !== $existing_id ) {
			if ( ! is_string( $existing_id ) ) {
				throw new \RuntimeException( 'The stored portable ID is not a string.' );
			}
			$this->assert_valid_id( $existing_id );
			if ( $post_id !== $this->find_post_id( $existing_id ) ) {
				throw new \RuntimeException( 'The portable ID is already assigned to a different WordPress item.' );
			}
			return $existing_id;
		}

		$portable_id = wp_generate_uuid4();
		if ( false === add_post_meta( $post_id, self::META_KEY, $portable_id, true ) ) {
			// Another request may have assigned the ID between the read and write.
			$existing_id = get_post_meta( $post_id, self::META_KEY, true );
			if ( is_string( $existing_id ) && '' !== $existing_id ) {
				$this->assert_valid_id( $existing_id );
				if ( $post_id !== $this->find_post_id( $existing_id ) ) {
					throw new \RuntimeException( 'The portable ID is already assigned to a different WordPress item.' );
				}
				return $existing_id;
			}
			throw new \RuntimeException( 'A portable ID could not be saved for the WordPress item.' );
		}

		return $portable_id;
	}

	/**
	 * Assigns a portable ID to new content first published in a linked workspace.
	 *
	 * @param string   $new_status New WordPress status.
	 * @param string   $old_status Previous WordPress status.
	 * @param \WP_Post $post       Content whose status changed.
	 */
	public function assign_newly_published( string $new_status, string $old_status, \WP_Post $post ): void {
		$source_identity = get_option( 'staticberg_source_identity', '' );
		if ( 'publish' === $new_status && 'publish' !== $old_status && 'wp_block' === $post->post_type && is_string( $source_identity ) && wp_is_uuid( $source_identity, 4 ) ) {
			( new PortablePatternsSync() )->assign_new_pattern_id( (int) $post->ID );
			return;
		}
		if (
			'publish' !== $new_status ||
			'publish' === $old_status ||
			! in_array( $post->post_type, array( 'post', 'page' ), true ) ||
			! is_string( $source_identity ) ||
			! wp_is_uuid( $source_identity, 4 )
		) {
			return;
		}

		$this->get_or_create( (int) $post->ID );
	}

	/**
	 * Explicitly includes or excludes one post/page from workspace source export.
	 *
	 * @param int  $post_id WordPress post/page ID.
	 * @param bool $excluded Whether to exclude the item from automatic source export.
	 * @throws \InvalidArgumentException When the ID is not a post or page.
	 * @throws \RuntimeException When the exclusion setting cannot be saved.
	 */
	public function set_export_excluded( int $post_id, bool $excluded ): void {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, array( 'post', 'page' ), true ) ) {
			throw new \InvalidArgumentException( 'Source export controls apply only to WordPress posts and pages.' );
		}
		if ( $excluded ) {
			update_post_meta( $post_id, self::EXCLUDED_META_KEY, '1' );
			if ( '1' !== get_post_meta( $post_id, self::EXCLUDED_META_KEY, true ) ) {
				throw new \RuntimeException( 'The source export exclusion could not be saved.' );
			}
			return;
		}

		delete_post_meta( $post_id, self::EXCLUDED_META_KEY );
		if ( metadata_exists( 'post', $post_id, self::EXCLUDED_META_KEY ) ) {
			throw new \RuntimeException( 'The source export exclusion could not be removed.' );
		}
	}

	/**
	 * Looks up the WordPress item currently mapped to a portable UUID.
	 *
	 * @param string $portable_id Portable UUID.
	 * @return int Matching post ID, or zero when no item is mapped.
	 * @throws \InvalidArgumentException|\RuntimeException When the identifier is invalid or the mapping is ambiguous.
	 */
	public function find_post_id( string $portable_id ): int {
		$this->assert_valid_id( $portable_id );
		$matches = get_posts(
			array(
				'post_type'              => array( 'post', 'page' ),
				'post_status'            => 'any',
				'posts_per_page'         => 2,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'meta_key'               => self::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Exact portable-ID lookup is required to prevent duplicate source records.
				'meta_value'             => $portable_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Exact portable-ID lookup is required to prevent duplicate source records.
			)
		);
		if ( count( $matches ) > 1 ) {
			throw new \RuntimeException( 'The portable ID is assigned to multiple WordPress items.' );
		}

		return empty( $matches ) ? 0 : (int) $matches[0];
	}

	/**
	 * Associates an imported portable UUID with its newly created WordPress item.
	 *
	 * @param int    $post_id     WordPress post ID.
	 * @param string $portable_id Portable source UUID.
	 * @throws \InvalidArgumentException When the item or ID is invalid.
	 * @throws \RuntimeException When the ID is already mapped or cannot be saved.
	 */
	public function assign( int $post_id, string $portable_id ): void {
		$this->assert_valid_id( $portable_id );
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, array( 'post', 'page' ), true ) ) {
			throw new \InvalidArgumentException( 'Portable IDs can only be assigned to posts and pages.' );
		}

		$mapped_post_id = $this->find_post_id( $portable_id );
		if ( 0 !== $mapped_post_id && $post_id !== $mapped_post_id ) {
			throw new \RuntimeException( 'The portable ID is already assigned to a different WordPress item.' );
		}
		$current_id = get_post_meta( $post_id, self::META_KEY, true );
		if ( '' !== $current_id && $portable_id !== $current_id ) {
			throw new \RuntimeException( 'The WordPress item is already linked to a different portable ID.' );
		}
		if ( '' === $current_id && false === add_post_meta( $post_id, self::META_KEY, $portable_id, true ) ) {
			throw new \RuntimeException( 'A portable ID could not be saved for the WordPress item.' );
		}
	}

	/**
	 * Ensures portable IDs use the stable UUID representation.
	 *
	 * @param string $portable_id Candidate portable identifier.
	 * @throws \InvalidArgumentException When the identifier is malformed.
	 */
	private function assert_valid_id( string $portable_id ): void {
		if ( ! wp_is_uuid( $portable_id, 4 ) ) {
			throw new \InvalidArgumentException( 'Portable IDs must be UUID version 4 values.' );
		}
	}
}
