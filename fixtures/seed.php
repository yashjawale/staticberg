<?php
/**
 * Seeds the disposable wp-env site with a Twenty Twenty-Five homepage fixture.
 *
 * Run through WP-CLI with `npm run env:fixture` after starting wp-env.
 *
 * @package Staticberg\Fixtures
 */

/**
 * Activates Twenty Twenty-Five and idempotently creates the one-page fixture.
 */
function staticberg_seed_fixture(): void {
	$theme = wp_get_theme( 'twentytwentyfive' );
	if ( ! $theme->exists() ) {
		WP_CLI::error( 'Twenty Twenty-Five is not installed in this WordPress environment.' );
	}

	switch_theme( 'twentytwentyfive' );

	$image_url = plugins_url( 'assets/fixture.svg', __FILE__ );
	$content   = <<<'STATICBERG_FIXTURE'
<!-- wp:navigation {"overlayMenu":"never","layout":{"type":"flex","justifyContent":"left"}} -->
<!-- wp:navigation-link {"label":"Home","url":"/","kind":"custom"} /-->
<!-- wp:navigation-link {"label":"Fixture image","url":"#fixture-image","kind":"custom"} /-->
<!-- /wp:navigation -->
<!-- wp:heading {"level":1} -->
<h1 class="wp-block-heading">Staticberg fixture</h1>
<!-- /wp:heading -->
<!-- wp:paragraph -->
<p>A one-page export fixture rendered with Twenty Twenty-Five.</p>
<!-- /wp:paragraph -->
<!-- wp:heading {"level":2,"anchor":"fixture-image"} -->
<h2 class="wp-block-heading" id="fixture-image">Local image</h2>
<!-- /wp:heading -->
<!-- wp:image {"sizeSlug":"large"} -->
<figure class="wp-block-image size-large"><img src="__STATICBERG_FIXTURE_IMAGE__" alt="A simple blue landscape illustration" /></figure>
<!-- /wp:image -->
STATICBERG_FIXTURE;
	$content   = str_replace( '__STATICBERG_FIXTURE_IMAGE__', esc_url( $image_url ), $content );

	$page = get_page_by_path( 'staticberg-fixture-home', OBJECT, 'page' );
	$post = array(
		'post_title'   => 'Staticberg fixture',
		'post_name'    => 'staticberg-fixture-home',
		'post_status'  => 'publish',
		'post_type'    => 'page',
		'post_content' => $content,
	);
	if ( $page instanceof WP_Post ) {
		$post['ID'] = $page->ID;
	}

	$page_id = wp_insert_post( $post, true );
	if ( is_wp_error( $page_id ) ) {
		WP_CLI::error( 'The Staticberg fixture homepage could not be created.' );
	}

	update_option( 'show_on_front', 'page' );
	update_option( 'page_on_front', (int) $page_id );
	update_option( 'blogname', 'Staticberg fixture' );
	WP_CLI::success( 'Twenty Twenty-Five is active and the Staticberg homepage fixture is ready.' );
}

staticberg_seed_fixture();
