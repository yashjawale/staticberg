<?php
/**
 * Seeds posts and pages from complete Gutenberg HTML files.
 *
 * @package Staticberg\Fixtures
 */

/**
 * Applies direct post and page files in deterministic filename order.
 */
function staticberg_seed_content_fixtures(): void {
	staticberg_seed_posts();
	staticberg_seed_pages();
}

/**
 * Creates or updates posts from complete `<slug>.html` files.
 */
function staticberg_seed_posts(): void {
	$post_paths = glob( __DIR__ . '/posts/*.html' );
	if ( false === $post_paths ) {
		WP_CLI::error( 'Post fixture files could not be discovered.' );
	}
	sort( $post_paths, SORT_STRING );

	foreach ( $post_paths as $post_path ) {
		$slug    = sanitize_title( basename( $post_path, '.html' ) );
		$content = staticberg_read_fixture_file( $post_path );
		if ( '' === $slug ) {
			WP_CLI::error( 'A post fixture filename is invalid.' );
		}

		$post = get_page_by_path( $slug, OBJECT, 'post' );
		$args = array(
			'post_title'   => staticberg_extract_content_title( $content, $slug ),
			'post_name'    => $slug,
			'post_status'  => 'publish',
			'post_type'    => 'post',
			'post_content' => $content,
		);
		if ( $post instanceof WP_Post ) {
			if ( $post->post_content === $content ) {
				continue;
			}
			$args['ID']         = $post->ID;
			$args['post_title'] = $post->post_title;
			$result             = wp_update_post( $args, true );
		} else {
			$result = wp_insert_post( $args, true );
		}
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( 'A post fixture could not be saved.' );
		}
	}
}

/**
 * Creates or updates pages from complete `<slug>.html` files.
 */
function staticberg_seed_pages(): void {
	$page_paths = glob( __DIR__ . '/pages/*.html' );
	if ( false === $page_paths ) {
		WP_CLI::error( 'Page fixture files could not be discovered.' );
	}
	sort( $page_paths, SORT_STRING );

	foreach ( $page_paths as $page_path ) {
		$slug    = sanitize_title( basename( $page_path, '.html' ) );
		$content = staticberg_read_fixture_file( $page_path );
		if ( '' === $slug ) {
			WP_CLI::error( 'A page fixture filename is invalid.' );
		}

		$page        = get_page_by_path( $slug, OBJECT, 'page' );
		$source_file = 'pages/' . basename( $page_path );
		if ( $page instanceof WP_Post && get_post_meta( $page->ID, '_staticberg_fixture_file', true ) !== $source_file ) {
			WP_CLI::error( 'A page fixture slug conflicts with an existing page.' );
		}

		$args = array(
			'post_title'   => staticberg_extract_content_title( $content, $slug ),
			'post_name'    => $slug,
			'post_status'  => 'publish',
			'post_type'    => 'page',
			'post_content' => $content,
		);
		if ( $page instanceof WP_Post ) {
			if ( $page->post_content === $content && $page->post_title === $args['post_title'] ) {
				continue;
			}
			$args['ID'] = $page->ID;
			$result     = wp_update_post( $args, true );
		} else {
			$result = wp_insert_post( $args, true );
		}
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( 'A page fixture could not be saved.' );
		}
		update_post_meta( (int) $result, '_staticberg_fixture_file', $source_file );
	}
}

/**
 * Extracts a title from the first H1 or falls back to a readable slug.
 *
 * @param string $content Gutenberg markup.
 * @param string $slug    Content slug.
 * @return string Content title.
 */
function staticberg_extract_content_title( string $content, string $slug ): string {
	if ( preg_match( '/<h1\b[^>]*>(.*?)<\/h1>/is', $content, $matches ) ) {
		$title = trim( wp_strip_all_tags( $matches[1] ) );
		if ( '' !== $title ) {
			return $title;
		}
	}

	return ucwords( str_replace( '-', ' ', $slug ) );
}

/**
 * Reads a tracked local fixture file.
 *
 * @param string $path File discovered under fixtures/posts/ or fixtures/pages/.
 * @return string File contents.
 */
function staticberg_read_fixture_file( string $path ): string {
	// These paths come only from globbing tracked fixture directories.
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- This reads a known tracked fixture file without requiring interactive WP_Filesystem credentials.
	$content = file_get_contents( $path );
	if ( false === $content || '' === trim( $content ) ) {
		WP_CLI::error( 'A fixture content file is missing or empty.' );
	}

	return trim( $content );
}
