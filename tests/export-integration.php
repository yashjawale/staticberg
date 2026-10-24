<?php
/**
 * Runs an end-to-end multi-page export test inside the disposable wp-env site.
 *
 * @package Staticberg\Tests
 */

/**
 * Creates a non-empty file beneath the integration fixture uploads directory.
 *
 * @param string $path    Destination file path.
 * @param string $content File contents.
 * @throws RuntimeException When the fixture file cannot be written.
 */
function staticberg_export_test_write_file( string $path, string $content ): void {
	// The fixture is written under a unique test-owned upload path.
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create test-owned fixture files for the HTTP export integration test.
	if ( ! wp_mkdir_p( dirname( $path ) ) || false === file_put_contents( $path, $content ) ) {
		throw new RuntimeException( 'An export integration fixture file could not be written.' );
	}
}

/**
 * Asserts an export integration condition with an actionable message.
 *
 * @param bool   $condition Whether the assertion passed.
 * @param string $message   Failure details.
 * @throws RuntimeException When an integration assertion fails.
 */
function staticberg_export_test_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( esc_html( $message ) );
	}
}

/**
 * Removes one integration output tree created by this test.
 *
 * @param string $directory Test-created output directory.
 */
function staticberg_export_test_remove_tree( string $directory ): void {
	if ( ! is_dir( $directory ) ) {
		return;
	}
	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $iterator as $entry ) {
		if ( $entry->isDir() && ! $entry->isLink() ) {
			// This is a temporary output tree created only by this integration test.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only test-created temporary output directories.
			rmdir( $entry->getPathname() );
		} else {
			wp_delete_file( $entry->getPathname() );
		}
	}
	// This is the temporary output root created only by this integration test.
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only the test-created temporary output root.
	rmdir( $directory );
}

/**
 * Verifies oversized route and asset responses fail rather than being staged truncated.
 *
 * @throws RuntimeException When either size limit is not enforced.
 */
function staticberg_export_test_assert_response_size_limits(): void {
	// Simulate a capped response with a tiny body; Content-Length proves truncation without a huge fixture file.
	$filter           = static function ( $preempt, array $args, string $url ) {
		$path = wp_parse_url( $url, PHP_URL_PATH );
		if ( '/staticberg-oversized-page/' === $path ) {
			$limit = 10 * 1024 * 1024;
		} elseif ( '/staticberg-oversized-asset.bin' === $path ) {
			$limit = 100 * 1024 * 1024;
		} else {
			return $preempt;
		}
		return array(
			'headers'  => array(
				'content-type'   => 'text/html',
				'content-length' => (string) ( $limit + 1 ),
			),
			'body'     => 'truncated response',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
		);
	};
	$output_directory = trailingslashit( sys_get_temp_dir() ) . 'staticberg-size-limit-' . wp_generate_password( 12, false );
	wp_mkdir_p( $output_directory );
	add_filter( 'pre_http_request', $filter, 10, 3 );
	$page_failed  = false;
	$asset_failed = false;
	try {
		try {
			\Staticberg\Renderer::get_instance()->render_document( home_url( '/staticberg-oversized-page/' ) );
		} catch ( \Staticberg\RenderException $exception ) {
			$page_failed = '36' === $exception->get_error_code();
		}
		try {
			\Staticberg\AssetCollector::get_instance()->collect(
				'<img src="' . esc_url( home_url( '/staticberg-oversized-asset.bin' ) ) . '">',
				home_url( '/' ),
				$output_directory
			);
		} catch ( \Staticberg\RenderException $exception ) {
			$asset_failed = '37' === $exception->get_error_code();
		}
	} finally {
		remove_filter( 'pre_http_request', $filter, 10 );
		staticberg_export_test_remove_tree( $output_directory );
	}
	staticberg_export_test_assert( $page_failed, 'An oversized rendered route response was not rejected.' );
	staticberg_export_test_assert( $asset_failed, 'An oversized local asset response was not rejected.' );
}

$uploads             = wp_upload_dir();
$fixture_root        = trailingslashit( $uploads['basedir'] ) . 'staticberg-export-e2e';
$fixture_url         = trailingslashit( $uploads['baseurl'] ) . 'staticberg-export-e2e';
$page_id             = 0;
$fixture_post_id     = 0;
$output_dirs         = array();
$missing_feed_filter = null;
$destination_urls    = array(
	'https://staticberg.example.test/',
	'https://staticberg.example.test/project/',
);

try {
	staticberg_export_test_assert_response_size_limits();
	staticberg_export_test_write_file( $fixture_root . '/css/main.css', '@import "nested/theme.css"; .hero { background-image: url(images/background.svg); } .absolute { background-image: url(/wp-content/uploads/staticberg-export-e2e/media/featured.svg); }' );
	staticberg_export_test_write_file( $fixture_root . '/css/nested/theme.css', '@font-face { src: url(../../fonts/site.woff2); }' );
	staticberg_export_test_write_file( $fixture_root . '/css/images/background.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>' );
	staticberg_export_test_write_file( $fixture_root . '/fonts/site.woff2', 'font-fixture' );
	staticberg_export_test_write_file( $fixture_root . '/media/featured.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>' );
	staticberg_export_test_write_file( $fixture_root . '/media/feed.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>' );
	staticberg_export_test_write_file( $fixture_root . '/media/page.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>' );
	staticberg_export_test_write_file( $fixture_root . '/media/inline-attribute.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>' );
	staticberg_export_test_write_file( $fixture_root . '/media/inline-block.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>' );
	staticberg_export_test_write_file( $fixture_root . '/manifest/site.webmanifest', '{"icons":[{"src":"icons/app.svg"}]}' );
	staticberg_export_test_write_file( $fixture_root . '/manifest/icons/app.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>' );
	staticberg_export_test_write_file( $fixture_root . '/downloads/guide.pdf', '%PDF-1.4 test fixture' );

	// Keep a literal stylesheet link in content to exercise linked-asset discovery in the renderer.
	// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- This integration fixture tests static asset collection from rendered HTML rather than WordPress enqueue registration.
	$page_content = '<!-- wp:html --><link rel="stylesheet" href="' . esc_url( $fixture_url . '/css/main.css' ) . '"><link rel="manifest" href="' . esc_url( $fixture_url . '/manifest/site.webmanifest' ) . '"><link rel="alternate" type="application/rss+xml" href="' . esc_url( get_feed_link( 'rss' ) ) . '"><meta property="og:image" content="' . esc_url( $fixture_url . '/media/featured.svg' ) . '"><img src="' . esc_url( $fixture_url . '/media/page.svg' ) . '" alt="Export fixture"><div style="background-image:url(' . esc_url( $fixture_url . '/media/inline-attribute.svg' ) . ')"></div><style>.probe{background-image:url(/wp-content/uploads/staticberg-export-e2e/media/inline-block.svg)}</style><a href="../">Parent route</a><a href="' . esc_url( $fixture_url . '/downloads/guide.pdf' ) . '" download>Download</a><!-- /wp:html -->';
	$page_id      = wp_insert_post(
		array(
			'post_title'   => 'Staticberg export integration page',
			'post_name'    => 'staticberg-export-e2e',
			'post_status'  => 'publish',
			'post_type'    => 'page',
			'post_content' => $page_content,
		),
		true
	);
	if ( is_wp_error( $page_id ) ) {
		throw new RuntimeException( 'The export integration page could not be created.' );
	}

	$post_content    = '<!-- wp:html --><p>Staticberg feed integration fixture</p><img src="' . esc_url( $fixture_url . '/media/feed.svg' ) . '" alt="Feed image"><!-- /wp:html -->';
	$fixture_post_id = wp_insert_post(
		array(
			'post_title'   => 'Staticberg export integration post',
			'post_name'    => 'staticberg-export-e2e-post',
			'post_status'  => 'publish',
			'post_type'    => 'post',
			'post_content' => $post_content,
		),
		true
	);
	if ( is_wp_error( $fixture_post_id ) ) {
		throw new RuntimeException( 'The export integration post could not be created.' );
	}

	// Simulate an advertised RSS route returning 404 so the build must prune its discovery link.
	$missing_feed_filter = static function ( $preempt, array $args, string $url ) {
		$path = wp_parse_url( $url, PHP_URL_PATH );
		if ( is_string( $path ) && str_ends_with( $path, '/feed/rss/' ) ) {
			return array(
				'headers'  => array( 'content-type' => 'application/rss+xml' ),
				'body'     => '',
				'response' => array(
					'code'    => 404,
					'message' => 'Not Found',
				),
				'cookies'  => array(),
			);
		}
		return $preempt;
	};
	add_filter( 'pre_http_request', $missing_feed_filter, 10, 3 );
	foreach ( $destination_urls as $destination_url ) {
		$output_dir    = trailingslashit( sys_get_temp_dir() ) . 'staticberg-export-e2e-' . wp_generate_password( 12, false );
		$output_dirs[] = $output_dir;
		$result        = \Staticberg\BuildService::get_instance()->build( $destination_url, $output_dir );
		$page_path     = 'staticberg-export-e2e/index.html';
		// Read only output files written by the build service under this test's private temp directory.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the generated feed from the test-owned build output.
		$feed = file_get_contents( $output_dir . '/feed.xml' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the generated page from the test-owned build output.
		$page_html = file_get_contents( $output_dir . '/' . $page_path );
		$css_path  = $output_dir . '/wp-content/uploads/staticberg-export-e2e/css/main.css';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the rewritten stylesheet from the test-owned build output.
		$css           = file_get_contents( $css_path );
		$expected_base = rtrim( $destination_url, '/' );

		staticberg_export_test_assert( in_array( 'index.html', $result['routes'], true ), 'The home route was not included.' );
		staticberg_export_test_assert( in_array( 'staticberg-export-e2e/index.html', $result['routes'], true ), 'The integration page route was not included.' );
		staticberg_export_test_assert( in_array( 'feed/index.html', $result['routes'], true ) && in_array( 'feed.xml', $result['routes'], true ), 'The default feed routes were not included.' );
		staticberg_export_test_assert( in_array( 'wp-sitemap.xml', $result['routes'], true ), 'The sitemap index route was not included.' );
		staticberg_export_test_assert( ! in_array( 'feed-rss.xml', $result['routes'], true ), 'A feed endpoint that returned 404 was incorrectly listed as exported.' );
		staticberg_export_test_assert( ! empty( array_filter( $result['warnings'], static fn( array $warning ): bool => 'feed/rss/index.html' === $warning['route'] ) ), 'A missing optional feed was not reported in build warnings.' );
		staticberg_export_test_assert( is_string( $page_html ) && str_contains( $page_html, 'Export fixture' ), 'The integration page was not rendered.' );
		staticberg_export_test_assert( is_string( $page_html ) && str_contains( $page_html, $expected_base . '/wp-content/uploads/staticberg-export-e2e/downloads/guide.pdf' ), 'The downloadable PDF link was not rewritten for static output.' );
		staticberg_export_test_assert( is_string( $page_html ) && str_contains( $page_html, 'href="' . $expected_base . '/"' ), 'A parent-relative link escaped or lost the destination prefix.' );
		staticberg_export_test_assert( is_string( $page_html ) && ! str_contains( $page_html, 'feed-rss.xml' ), 'A feed discovery link remained for an endpoint that returned 404.' );
		staticberg_export_test_assert( is_string( $page_html ) && str_contains( $page_html, $expected_base . '/wp-content/uploads/staticberg-export-e2e/media/inline-attribute.svg' ), 'The inline style attribute URL was not rewritten.' );
		staticberg_export_test_assert( is_string( $page_html ) && str_contains( $page_html, $expected_base . '/wp-content/uploads/staticberg-export-e2e/media/inline-block.svg' ), 'The inline style block URL was not rewritten.' );
		staticberg_export_test_assert( is_string( $page_html ) && ! str_contains( $page_html, untrailingslashit( home_url( '/' ) ) ), 'The rendered page still contains the source-site origin.' );
		staticberg_export_test_assert( is_string( $page_html ) && ! str_contains( strtolower( $page_html ), strtolower( rawurlencode( untrailingslashit( home_url( '/' ) ) ) ) ), 'The rendered page still contains an encoded source-site origin.' );
		staticberg_export_test_assert( is_file( $output_dir . '/wp-content/uploads/staticberg-export-e2e/downloads/guide.pdf' ), 'The downloadable PDF was not copied.' );
		staticberg_export_test_assert( is_file( $output_dir . '/wp-content/uploads/staticberg-export-e2e/media/inline-attribute.svg' ), 'An inline style attribute dependency was not copied.' );
		staticberg_export_test_assert( is_file( $output_dir . '/wp-content/uploads/staticberg-export-e2e/media/inline-block.svg' ), 'An inline style block dependency was not copied.' );
		staticberg_export_test_assert( is_string( $feed ) && str_contains( $feed, $expected_base . '/wp-content/uploads/staticberg-export-e2e/media/feed.svg' ), 'The feed image URL was not rewritten for static output.' );
		staticberg_export_test_assert( is_file( $output_dir . '/wp-content/uploads/staticberg-export-e2e/css/nested/theme.css' ), 'An imported stylesheet was not copied.' );
		staticberg_export_test_assert( is_file( $output_dir . '/wp-content/uploads/staticberg-export-e2e/css/images/background.svg' ), 'A CSS background image was not copied.' );
		staticberg_export_test_assert( is_file( $output_dir . '/wp-content/uploads/staticberg-export-e2e/fonts/site.woff2' ), 'A nested CSS font was not copied.' );
		staticberg_export_test_assert( is_string( $css ) && str_contains( $css, $expected_base . '/wp-content/uploads/staticberg-export-e2e/media/featured.svg' ), 'An absolute CSS asset URL was not rewritten.' );
		staticberg_export_test_assert( is_string( $css ) && ! str_contains( $css, untrailingslashit( home_url( '/' ) ) ), 'The copied stylesheet still contains the source-site origin.' );
		staticberg_export_test_assert( is_file( $output_dir . '/wp-content/uploads/staticberg-export-e2e/manifest/icons/app.svg' ), 'A web manifest icon was not copied.' );
		staticberg_export_test_assert( is_file( $output_dir . '/wp-sitemap.xml' ), 'The WordPress sitemap index was not exported.' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read robots.txt from the test-owned build output.
		$robots = file_get_contents( $output_dir . '/robots.txt' );
		staticberg_export_test_assert( is_file( $output_dir . '/robots.txt' ) && str_contains( (string) $robots, $expected_base . '/wp-sitemap.xml' ), 'robots.txt does not reference the static sitemap.' );
		staticberg_export_test_assert( is_file( $output_dir . '/feed/index.html' ) && is_file( $output_dir . '/feed.xml' ), 'The WordPress post feed endpoints were not exported.' );
	}
} finally {
	if ( is_callable( $missing_feed_filter ) ) {
		remove_filter( 'pre_http_request', $missing_feed_filter, 10 );
	}
	if ( $page_id > 0 ) {
		wp_delete_post( $page_id, true );
	}
	if ( $fixture_post_id > 0 ) {
		wp_delete_post( $fixture_post_id, true );
	}
	foreach ( $output_dirs as $output_dir ) {
		staticberg_export_test_remove_tree( $output_dir );
	}
	staticberg_export_test_remove_tree( $fixture_root );
}

WP_CLI::success( 'Multi-page export integration checks passed for root and project destinations.' );
