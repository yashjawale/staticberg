<?php
/**
 * Focused regression check for restoring local page relationships after a failed portable import.
 *
 * @package Staticberg\Tests
 */

/**
 * Forces an import failure after relationship application and verifies rollback restores local state.
 *
 * @param \Staticberg\PortableSource\PortableSourceImporter $importer Source importer under test.
 * @param array<string, mixed>                              $source Source fixture with a mapped parent page.
 * @param int                                               $page_id Managed child page ID.
 * @param int                                               $local_parent_id Unmapped local parent page ID.
 * @param int                                               $global_styles_id Active theme global-style post ID.
 * @param string                                            $source_directory Directory containing the source media fixture.
 */
function staticberg_source_import_test_relationship_rollback( \Staticberg\PortableSource\PortableSourceImporter $importer, array $source, int $page_id, int $local_parent_id, int $global_styles_id, string $source_directory ): void {
	$failure_source                                     = $source;
	$failure_source['pages'][0]['metadata']['title']    = 'Rollback page relationship update';
	$failure_source['pages'][0]['metadata']['template'] = 'rollback-template.php';
	$failure_source['themeCustomizations']['globalStyles']['styles']['color']['text'] = '#556677';
	$template_filter = static function ( array $templates ): array {
		$templates['rollback-template.php'] = 'Rollback template fixture';
		return $templates;
	};
	add_filter( 'theme_page_templates', $template_filter );

	$failure_triggered = false;
	$failure_filter    = static function ( array $data, array $postarr ) use ( $global_styles_id, &$failure_triggered ): array {
		if ( (int) ( $postarr['ID'] ?? 0 ) === $global_styles_id && ! $failure_triggered ) {
			$failure_triggered = true;
			throw new RuntimeException( 'Simulated failure after portable page relationships were applied.' );
		}
		return $data;
	};
	add_filter( 'wp_insert_post_data', $failure_filter, 10, 2 );
	$failure_caught = false;
	try {
		try {
			$importer->import( $failure_source, $source_directory, true );
		} catch ( RuntimeException $exception ) {
			$failure_caught = true;
		}
	} finally {
		remove_filter( 'wp_insert_post_data', $failure_filter, 10 );
		remove_filter( 'theme_page_templates', $template_filter );
	}

	staticberg_source_import_test_assert( $failure_triggered && $failure_caught, 'The import did not fail at the post-relationship rollback checkpoint.' );
	staticberg_source_import_test_assert( (int) get_post( $page_id )->post_parent === $local_parent_id, 'Rollback did not restore the page parent that existed before import.' );
	staticberg_source_import_test_assert( 'local-only-template.php' === get_page_template_slug( $page_id ), 'Rollback did not restore the page template that existed before import.' );
}
