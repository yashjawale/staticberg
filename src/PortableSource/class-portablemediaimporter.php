<?php
/**
 * Imports portable public media files as mapped WordPress attachments.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

/**
 * Creates attachments for source media without replacing unrelated uploads.
 */
final class PortableMediaImporter {
	/**
	 * Imports source media and records created attachment IDs for rollback.
	 *
	 * @param array<string, mixed>                                    $entities Validated portable entities.
	 * @param string                                                  $source_root Canonical source directory.
	 * @param array{created: list<int>, mappings: array<string, int>} $state Mutable transaction state.
	 * @throws \InvalidArgumentException When media conflicts with existing local data.
	 * @throws \RuntimeException When an attachment cannot be created.
	 */
	public function apply( array $entities, string $source_root, array &$state ): void {
		$media_records = $entities['media'] ?? array();
		if ( array() === $media_records ) {
			return;
		}
		if ( ! function_exists( 'wp_upload_bits' ) || ! function_exists( 'wp_insert_attachment' ) ) {
			throw new \RuntimeException( 'WordPress media functions are unavailable.' );
		}
		$public_root = realpath( $source_root . DIRECTORY_SEPARATOR . 'public' );
		if ( false === $public_root ) {
			throw new \InvalidArgumentException( 'The portable public media directory is missing.' );
		}
		foreach ( $media_records as $record ) {
			$portable_id = $record['id'];
			$source_path = realpath( $public_root . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $record['path'] ) );
			if ( false === $source_path || ! is_file( $source_path ) || ! str_starts_with( $source_path, rtrim( $public_root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR ) ) {
				throw new \InvalidArgumentException( 'A portable media file is missing or outside public/.' );
			}
			$incoming_hash = hash_file( 'sha256', $source_path );
			if ( ! is_string( $incoming_hash ) ) {
				throw new \RuntimeException( 'A portable media file could not be fingerprinted.' );
			}
			$attachment = $this->find_attachment( $portable_id );
			if ( null !== $attachment ) {
				$baseline   = get_post_meta( $attachment, '_staticberg_source_media_baseline', true );
				$local      = get_attached_file( $attachment );
				$local_hash = is_string( $local ) && is_file( $local ) ? hash_file( 'sha256', $local ) : false;
				if ( ! is_string( $baseline ) || ! hash_equals( $baseline, $incoming_hash ) || ! is_string( $local_hash ) || ! hash_equals( $baseline, $local_hash ) ) {
					throw new \InvalidArgumentException( 'Portable media has conflicting source and WordPress attachment changes.' );
				}
				$state['mappings'][ $portable_id ] = $attachment;
				continue;
			}
			$bytes = file_get_contents( $source_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a validated source-local media file, not a remote URL.
			if ( ! is_string( $bytes ) ) {
				throw new \RuntimeException( 'A portable media file could not be read.' );
			}
			$filename = basename( $record['path'] );
			$upload   = wp_upload_bits( $filename, null, $bytes );
			if ( ! empty( $upload['error'] ) || empty( $upload['file'] ) ) {
				throw new \RuntimeException( 'A portable media file could not be copied into the WordPress uploads directory.' );
			}
			$filetype      = wp_check_filetype( $filename );
			$post          = array(
				'post_mime_type' => $filetype['type'] ?? 'application/octet-stream',
				'post_title'     => pathinfo( $filename, PATHINFO_FILENAME ),
				'post_status'    => 'inherit',
			);
			$attachment_id = wp_insert_attachment( $post, $upload['file'] );
			if ( is_wp_error( $attachment_id ) || ! is_int( $attachment_id ) || $attachment_id < 1 ) {
				wp_delete_file( $upload['file'] );
				throw new \RuntimeException( 'A WordPress attachment could not be created for portable media.' );
			}
			$state['created'][]                = $attachment_id;
			$state['mappings'][ $portable_id ] = $attachment_id;
			update_post_meta( $attachment_id, '_staticberg_source_media_id', $portable_id );
			update_post_meta( $attachment_id, '_staticberg_source_media_path', $record['path'] );
			update_post_meta( $attachment_id, '_staticberg_source_media_baseline', $incoming_hash );
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', $record['altText'] ?? '' );
			$updated_id      = wp_update_post(
				array(
					'ID'           => $attachment_id,
					'post_excerpt' => $record['caption'] ?? '',
					'post_content' => $record['description'] ?? '',
				)
			);
			$attachment_post = get_post( $attachment_id );
			if (
				is_wp_error( $updated_id ) ||
				(int) $updated_id !== $attachment_id ||
				! $attachment_post instanceof \WP_Post ||
				( $record['caption'] ?? '' ) !== $attachment_post->post_excerpt ||
				( $record['description'] ?? '' ) !== $attachment_post->post_content ||
				get_post_meta( $attachment_id, '_staticberg_source_media_id', true ) !== $portable_id ||
				get_post_meta( $attachment_id, '_staticberg_source_media_baseline', true ) !== $incoming_hash ||
				get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) !== ( $record['altText'] ?? '' )
			) {
				throw new \RuntimeException( 'Portable attachment metadata could not be saved.' );
			}
			if ( wp_attachment_is_image( $attachment_id ) ) {
				require_once ABSPATH . 'wp-admin/includes/image.php';
				$metadata = wp_generate_attachment_metadata( $attachment_id, $upload['file'] );
				if ( is_array( $metadata ) ) {
					wp_update_attachment_metadata( $attachment_id, $metadata );
				}
			}
		}
	}

	/**
	 * Deletes only attachments created during this import attempt.
	 *
	 * @param array{created: list<int>, mappings: array<string, int>} $state Transaction state.
	 * @return bool Whether all created attachments were removed.
	 */
	public function rollback( array $state ): bool {
		$success = true;
		foreach ( array_reverse( $state['created'] ) as $attachment_id ) {
			if ( false === wp_delete_attachment( $attachment_id, true ) ) {
				$success = false;
			}
		}
		return $success;
	}

	/**
	 * Finds an existing attachment by stable portable media UUID.
	 *
	 * @param string $portable_id Stable source media ID.
	 * @return int|null Attachment ID, if mapped.
	 * @throws \InvalidArgumentException When the mapping is duplicated or belongs to a non-attachment.
	 */
	private function find_attachment( string $portable_id ): ?int {
		$matches = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => 2,
				'fields'         => 'ids',
				'meta_key'       => '_staticberg_source_media_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Stable source-ID lookup is the explicit attachment mapping contract.
				'meta_value'     => $portable_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Stable source-ID lookup is the explicit attachment mapping contract.
			)
		);
		if ( 1 < count( $matches ) ) {
			throw new \InvalidArgumentException( 'A portable media ID maps to multiple WordPress attachments.' );
		}
		return isset( $matches[0] ) ? (int) $matches[0] : null;
	}
}
