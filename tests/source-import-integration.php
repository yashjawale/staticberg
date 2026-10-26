<?php
/**
 * Exercises portable source import, idempotence, and three-way conflict detection.
 *
 * @package Staticberg\Tests
 */

use Staticberg\PortableIdMapper;
use Staticberg\PortableSourceImporter;
use Staticberg\PortableSourceReader;

/**
 * Asserts a portable source import integration condition.
 *
 * @param bool   $condition Whether the assertion passed.
 * @param string $message Failure details.
 * @throws RuntimeException When an integration assertion fails.
 */
function staticberg_source_import_test_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( esc_html( $message ) );
	}
}

$source                                = ( new PortableSourceReader() )->read( '/var/www/html/wp-content/plugins/staticberg/fixtures/source' );
$source_id                             = wp_generate_uuid4();
$record_id                             = wp_generate_uuid4();
$record                                = $source['pages'][0];
$record['metadata']['id']              = $record_id;
$record['metadata']['slug']            = 'staticberg-import-' . strtolower( str_replace( '-', '', $record_id ) );
$record['metadata']['title']           = 'Staticberg Import Integration';
$source['configuration']['site']['id'] = $source_id;
$source['pages']                       = array( $record );
$importer                              = new PortableSourceImporter();
$imported_page_id                      = 0;

try {
	$first = $importer->import( $source );
	staticberg_source_import_test_assert( 1 === $first['created'], 'The first source import did not create one page.' );
	$imported_page_id = ( new PortableIdMapper() )->find_post_id( $record_id );
	staticberg_source_import_test_assert( 0 !== $imported_page_id, 'The imported page was not mapped to its portable ID.' );

	$second = $importer->import( $source );
	staticberg_source_import_test_assert( 1 === $second['unchanged'], 'Importing an unchanged source was not idempotent.' );

	$source['pages'][0]['metadata']['title'] = 'Updated by portable source';
	$updated                                 = $importer->import( $source );
	staticberg_source_import_test_assert( 1 === $updated['updated'], 'An incoming-only change did not update the managed page.' );
	staticberg_source_import_test_assert( 'Updated by portable source' === get_post( $imported_page_id )->post_title, 'The incoming title was not applied.' );

	wp_update_post(
		array(
			'ID'           => $imported_page_id,
			'post_content' => '<!-- wp:paragraph --><p>Local edit</p><!-- /wp:paragraph -->',
		)
	);
	$source['pages'][0]['metadata']['title'] = 'Updated again in source';
	$conflict_detected                       = false;
	try {
		$importer->import( $source );
	} catch ( InvalidArgumentException $exception ) {
		$conflict_detected = str_contains( $exception->getMessage(), 'conflicting local and incoming edits' );
	}
	staticberg_source_import_test_assert( $conflict_detected, 'Divergent local and incoming edits were not rejected.' );
	staticberg_source_import_test_assert( 'Updated by portable source' === get_post( $imported_page_id )->post_title, 'A rejected source conflict changed the local page.' );
	WP_CLI::success( 'Portable source import integration checks passed.' );
} finally {
	if ( 0 !== $imported_page_id ) {
		wp_delete_post( $imported_page_id, true );
	}
	delete_option( 'staticberg_source_identity' );
}
