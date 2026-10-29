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
	 * @param array<string, mixed>                                                                                $entities Validated portable entities.
	 * @param string                                                                                              $source_root Canonical source directory.
	 * @param array{created: list<int>, mappings: array<string, int>, updated?: array<int, array<string, mixed>>} $state Mutable transaction state.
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
				if ( ! is_string( $baseline ) || ! is_string( $local_hash ) ) {
					throw new \InvalidArgumentException( 'Portable media has conflicting source and WordPress attachment changes.' );
				}
				// Preserve workspace-only attachment edits when the incoming source still matches its baseline.
				if ( ! hash_equals( $baseline, $local_hash ) && hash_equals( $baseline, $incoming_hash ) ) {
					$state['mappings'][ $portable_id ] = $attachment;
					continue;
				}
				if ( ! hash_equals( $baseline, $local_hash ) && ! hash_equals( $local_hash, $incoming_hash ) ) {
					throw new \InvalidArgumentException( 'Portable media has conflicting source and WordPress attachment changes.' );
				}
				$incoming_metadata = $this->metadata_values( $record );
				$current_metadata  = $this->current_metadata( $attachment );
				$metadata_baseline = get_post_meta( $attachment, '_staticberg_source_media_metadata_baseline', true );
				if ( ! is_array( $metadata_baseline ) ) {
					$metadata_baseline = $current_metadata;
				}
				if ( $current_metadata !== $metadata_baseline && $current_metadata !== $incoming_metadata && $incoming_metadata !== $metadata_baseline ) {
					throw new \InvalidArgumentException( 'Portable media metadata has conflicting source and WordPress attachment changes.' );
				}
				$preserve_local_metadata = $current_metadata !== $metadata_baseline && $incoming_metadata === $metadata_baseline;
				if ( ! hash_equals( $baseline, $incoming_hash ) || $current_metadata !== $incoming_metadata ) {
					$this->backup_attachment( $attachment, $local, $state );
					if ( ! hash_equals( $local_hash, $incoming_hash ) && false === copy( $source_path, $local ) ) {
						throw new \RuntimeException( 'A portable media update could not replace the mapped attachment file.' );
					}
					if ( ! hash_equals( $local_hash, $incoming_hash ) ) {
						$filetype = wp_check_filetype( basename( $record['path'] ) );
						wp_update_post(
							array(
								'ID'             => $attachment,
								'post_mime_type' => $filetype['type'] ?? 'application/octet-stream',
							)
						);
						if ( wp_attachment_is_image( $attachment ) ) {
							require_once ABSPATH . 'wp-admin/includes/image.php';
							$generated = wp_generate_attachment_metadata( $attachment, $local );
							if ( is_array( $generated ) ) {
								wp_update_attachment_metadata( $attachment, $generated );
							}
						}
					}
					if ( ! $preserve_local_metadata ) {
						$this->write_metadata( $attachment, $incoming_metadata );
					}
					update_post_meta( $attachment, '_staticberg_source_media_baseline', $incoming_hash );
					if ( ! $preserve_local_metadata ) {
						update_post_meta( $attachment, '_staticberg_source_media_metadata_baseline', $incoming_metadata );
					}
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
			$incoming_metadata = $this->metadata_values( $record );
			$this->write_metadata( $attachment_id, $incoming_metadata );
			update_post_meta( $attachment_id, '_staticberg_source_media_metadata_baseline', $incoming_metadata );
			$attachment_post = get_post( $attachment_id );
			if (
				! $attachment_post instanceof \WP_Post ||
				$incoming_metadata['caption'] !== $attachment_post->post_excerpt ||
				$incoming_metadata['description'] !== $attachment_post->post_content ||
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
	 * Removes created attachments and restores existing attachments updated during this import attempt.
	 *
	 * @param array{created: list<int>, mappings: array<string, int>, updated?: array<int, array<string, mixed>>} $state Transaction state.
	 * @return bool Whether attachment state was restored.
	 */
	public function rollback( array $state ): bool {
		$success = true;
		foreach ( $state['updated'] ?? array() as $attachment_id => $backup ) {
			if ( false === copy( $backup['backup_file'], $backup['file'] ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- Restore bytes from the private transaction backup to the attachment's validated path.
				$success = false;
			} else {
				wp_delete_file( $backup['backup_file'] );
			}
			wp_update_post(
				array(
					'ID'             => $attachment_id,
					'post_mime_type' => $backup['mime_type'],
					'post_excerpt'   => $backup['caption'],
					'post_content'   => $backup['description'],
				)
			);
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', $backup['alt'] );
			update_post_meta( $attachment_id, '_staticberg_source_media_baseline', $backup['baseline'] );
			update_post_meta( $attachment_id, '_staticberg_source_media_metadata_baseline', $backup['metadata_baseline'] );
			if ( $backup['attachment_metadata_exists'] ) {
				wp_update_attachment_metadata( $attachment_id, $backup['attachment_metadata'] );
			} else {
				delete_post_meta( $attachment_id, '_wp_attachment_metadata' );
			}
		}
		foreach ( array_reverse( $state['created'] ) as $attachment_id ) {
			if ( false === wp_delete_attachment( $attachment_id, true ) ) {
				$success = false;
			}
		}
		return $success;
	}

	/**
	 * Deletes temporary byte backups after a successful import commit.
	 *
	 * @param array<string, mixed> $state Transaction state.
	 */
	public function commit( array $state ): void {
		foreach ( $state['updated'] ?? array() as $backup ) {
			wp_delete_file( $backup['backup_file'] );
		}
	}

	/**
	 * Captures an existing mapped attachment once before a source update.
	 *
	 * @param int    $attachment_id Attachment post ID.
	 * @param string $file Existing local attachment file.
	 * @param array  $state Mutable transaction state.
	 * @throws \RuntimeException When the attachment cannot be backed up.
	 */
	private function backup_attachment( int $attachment_id, string $file, array &$state ): void {
		if ( isset( $state['updated'][ $attachment_id ] ) ) {
			return;
		}
		$backup_file = wp_tempnam( 'staticberg-media-backup' );
		$post        = get_post( $attachment_id );
		if ( false === $backup_file || ! copy( $file, $backup_file ) || ! $post instanceof \WP_Post ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- Copy one validated local attachment to a temporary rollback file.
			if ( is_string( $backup_file ) ) {
				wp_delete_file( $backup_file );
			}
			throw new \RuntimeException( 'An existing portable attachment could not be backed up for rollback.' );
		}
		$state['updated'][ $attachment_id ] = array(
			'file'                       => $file,
			'backup_file'                => $backup_file,
			'mime_type'                  => $post->post_mime_type,
			'attachment_metadata_exists' => metadata_exists( 'post', $attachment_id, '_wp_attachment_metadata' ),
			'attachment_metadata'        => get_post_meta( $attachment_id, '_wp_attachment_metadata', true ),
			'caption'                    => $post->post_excerpt,
			'description'                => $post->post_content,
			'alt'                        => (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'baseline'                   => get_post_meta( $attachment_id, '_staticberg_source_media_baseline', true ),
			'metadata_baseline'          => get_post_meta( $attachment_id, '_staticberg_source_media_metadata_baseline', true ),
		);
	}

	/**
	 * Returns normalized portable metadata fields for three-way comparison.
	 *
	 * @param array<string, mixed> $record Portable media entity.
	 * @return array{altText: string, caption: string, description: string} Normalized values.
	 */
	private function metadata_values( array $record ): array {
		return array(
			'altText'     => $record['altText'] ?? '',
			'caption'     => $record['caption'] ?? '',
			'description' => $record['description'] ?? '',
		);
	}

	/**
	 * Reads portable metadata from a mapped attachment.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return array{altText: string, caption: string, description: string} Current values.
	 */
	private function current_metadata( int $attachment_id ): array {
		$post = get_post( $attachment_id );
		return array(
			'altText'     => (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'caption'     => $post instanceof \WP_Post ? $post->post_excerpt : '',
			'description' => $post instanceof \WP_Post ? $post->post_content : '',
		);
	}

	/**
	 * Persists normalized metadata on an attachment.
	 *
	 * @param int   $attachment_id Attachment post ID.
	 * @param array $metadata Normalized portable values.
	 */
	private function write_metadata( int $attachment_id, array $metadata ): void {
		update_post_meta( $attachment_id, '_wp_attachment_image_alt', $metadata['altText'] );
		wp_update_post(
			array(
				'ID'           => $attachment_id,
				'post_excerpt' => $metadata['caption'],
				'post_content' => $metadata['description'],
			)
		);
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
