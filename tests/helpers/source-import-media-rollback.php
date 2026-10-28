<?php
/**
 * Focused attachment update and rollback regression check.
 *
 * @package Staticberg\Tests
 */

use Staticberg\PortableSource\PortableMediaImporter;

/**
 * Updates mapped media to a different extension, mutates metadata, then checks transaction rollback.
 *
 * @param int    $attachment_id Imported attachment post ID.
 * @param string $portable_id Stable media ID used by the source fixture.
 * @param string $local_file Current attachment file path.
 * @param string $temporary_root Test-owned temporary root.
 */
function staticberg_source_import_test_media_rollback( int $attachment_id, string $portable_id, string $local_file, string $temporary_root ): void {
	$rollback_media_root = $temporary_root . '/media-rollback-source';
	wp_mkdir_p( $rollback_media_root . '/public' );
	file_put_contents( $rollback_media_root . '/public/changed-media.txt', 'transactional media update' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create an incoming media version for rollback coverage.
	$original_post     = get_post( $attachment_id );
	$metadata_exists   = metadata_exists( 'post', $attachment_id, '_wp_attachment_metadata' );
	$original_metadata = get_post_meta( $attachment_id, '_wp_attachment_metadata', true );
	$original_bytes    = file_get_contents( $local_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Capture the test attachment before the transactional update.
	$attachment        = get_post( $attachment_id );
	$record            = array(
		'id'          => $portable_id,
		'path'        => 'changed-media.txt',
		'altText'     => (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
		'caption'     => (string) $attachment->post_excerpt,
		'description' => (string) $attachment->post_content,
	);
	$state             = array(
		'created'  => array(),
		'mappings' => array(),
	);
	$importer          = new PortableMediaImporter();
	$importer->apply( array( 'media' => array( $record ) ), $rollback_media_root, $state );
	staticberg_source_import_test_assert( ( get_post( $attachment_id )->post_mime_type ?? '' ) === 'text/plain', 'An incoming media extension change did not update the attachment MIME type.' );
	update_post_meta( $attachment_id, '_wp_attachment_metadata', array( 'file' => 'transaction-mutated-metadata' ) );
	staticberg_source_import_test_assert( $importer->rollback( $state ), 'The direct media rollback operation reported failure.' );
	$restored_post = get_post( $attachment_id );
	staticberg_source_import_test_assert( $original_post instanceof WP_Post && $restored_post instanceof WP_Post && $original_post->post_mime_type === $restored_post->post_mime_type, 'Media rollback did not restore the original attachment MIME type.' );
	staticberg_source_import_test_assert( is_string( $original_bytes ) && hash_equals( $original_bytes, file_get_contents( $local_file ) ), 'Media rollback did not restore the original attachment bytes.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify the attachment after rollback.
	staticberg_source_import_test_assert( metadata_exists( 'post', $attachment_id, '_wp_attachment_metadata' ) === $metadata_exists && get_post_meta( $attachment_id, '_wp_attachment_metadata', true ) === $original_metadata, 'Media rollback did not restore the original attachment metadata.' );
}
