<?php
/**
 * Selects the default posts homepage and Twenty Twenty-Five for wp-env.
 *
 * Run through WP-CLI with `npm run env:fixture` after starting wp-env.
 *
 * @package Staticberg\Fixtures
 */

use Staticberg\Cli\CLI;

/**
 * Activates Twenty Twenty-Five and restores WordPress's default homepage mode.
 */
function staticberg_seed_fixture(): void {
	$theme = wp_get_theme( 'twentytwentyfive' );
	if ( ! $theme->exists() ) {
		WP_CLI::error( 'Twenty Twenty-Five is not installed in this WordPress environment.' );
	}

	switch_theme( 'twentytwentyfive' );
	update_option( 'show_on_front', 'posts' );
	update_option( 'page_on_front', 0 );

	$fixture_page = get_page_by_path( 'staticberg-fixture-home', OBJECT, 'page' );
	if ( $fixture_page instanceof WP_Post ) {
		wp_delete_post( $fixture_page->ID, true );
		if ( 'Staticberg fixture' === get_option( 'blogname' ) ) {
			update_option( 'blogname', 'staticberg' );
		}
	}

	require_once __DIR__ . '/seed-content.php';
	staticberg_seed_content_fixtures();

	WP_CLI::success( 'Twenty Twenty-Five is active and WordPress’s default posts homepage is selected.' );
}

staticberg_seed_fixture();
