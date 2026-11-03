<?php
/**
 * Exercises stable portable IDs against the disposable wp-env database.
 *
 * @package Staticberg\Tests
 */

use Staticberg\PortableSource\PortableIdMapper;

/**
 * Asserts a source-ID integration condition with an actionable message.
 *
 * @param bool   $condition Whether the assertion passed.
 * @param string $message   Failure details.
 * @throws RuntimeException When an integration assertion fails.
 */
function staticberg_source_id_test_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( esc_html( $message ) );
	}
}

$created_ids = array();
try {
	$mapper         = new PortableIdMapper();
	$source_post_id = wp_insert_post(
		array(
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'Staticberg portable ID fixture',
			'post_content' => 'Source identity integration fixture.',
		),
		true
	);
	staticberg_source_id_test_assert( ! is_wp_error( $source_post_id ), 'A source-ID fixture post could not be created.' );
	$created_ids[] = (int) $source_post_id;

	$portable_id = $mapper->get_or_create( (int) $source_post_id );
	staticberg_source_id_test_assert( wp_is_uuid( $portable_id, 4 ), 'A generated portable ID was not a UUID v4.' );
	staticberg_source_id_test_assert( $portable_id === $mapper->get_or_create( (int) $source_post_id ), 'Repeated lookup changed the portable ID.' );
	staticberg_source_id_test_assert( (int) $source_post_id === $mapper->find_post_id( $portable_id ), 'Portable ID lookup did not resolve its WordPress post.' );

	$imported_page_id = wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => 'publish',
			'post_title'  => 'Staticberg imported ID fixture',
		),
		true
	);
	staticberg_source_id_test_assert( ! is_wp_error( $imported_page_id ), 'An imported-ID fixture page could not be created.' );
	$created_ids[] = (int) $imported_page_id;
	$mapper->assign( (int) $imported_page_id, wp_generate_uuid4() );

	$duplicate_was_rejected = false;
	try {
		$mapper->assign( (int) $imported_page_id, $portable_id );
	} catch ( RuntimeException $exception ) {
		$duplicate_was_rejected = true;
	}
	staticberg_source_id_test_assert( $duplicate_was_rejected, 'Assigning a second portable ID to one page was not rejected.' );

	WP_CLI::success( 'Portable source ID integration checks passed.' );
} finally {
	foreach ( $created_ids as $created_id ) {
		wp_delete_post( $created_id, true );
	}
}
