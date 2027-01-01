<?php
/**
 * Runs an end-to-end multi-page export test inside the disposable wp-env site.
 *
 * @package Staticberg\Tests
 */

use Staticberg\Build\OutputPackager;

require_once __DIR__ . '/helpers.php';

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
 * Creates one test-owned taxonomy term and returns its database ID.
 *
 * @param string $name     Term name.
 * @param string $taxonomy Taxonomy name.
 * @param int    $parent_id Optional parent term ID.
 * @return int Created term ID.
 * @throws RuntimeException When the term cannot be created.
 */
function staticberg_export_test_create_term( string $name, string $taxonomy, int $parent_id = 0 ): int {
	$term = wp_insert_term(
		$name,
		$taxonomy,
		array(
			'slug'   => sanitize_title( $name ),
			'parent' => $parent_id,
		)
	);
	if ( is_wp_error( $term ) ) {
		throw new RuntimeException( 'An export integration taxonomy term could not be created.' );
	}

	return (int) $term['term_id'];
}

/**
 * Verifies that a test-owned output file contains well-formed XML.
 *
 * @param string $path XML file path.
 * @param string $message Failure details.
 * @throws RuntimeException When the document is malformed or unreadable.
 */
function staticberg_export_test_assert_xml( string $path, string $message ): void {
	$previous = libxml_use_internal_errors( true );
	$document = new DOMDocument();
	$valid    = $document->load( $path, LIBXML_NONET | LIBXML_NOBLANKS );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );
	staticberg_source_test_assert( $valid, $message );
}

/**
 * Creates a sorted content snapshot while normalizing generated XML timestamps.
 *
 * @param string $directory Completed build output.
 * @return array<string, string> Relative file paths mapped to SHA-256 digests.
 */
function staticberg_export_test_snapshot( string $directory ): array {
	$snapshot = array();
	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS )
	);
	foreach ( $iterator as $file ) {
		if ( ! $file->isFile() ) {
			continue;
		}
		$relative_path = substr( $file->getPathname(), strlen( trailingslashit( $directory ) ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Hash files from the two test-owned build output trees.
		$content = file_get_contents( $file->getPathname() );
		if ( 'staticberg-manifest.json' === $relative_path ) {
			$manifest = json_decode( (string) $content, true );
			if ( is_array( $manifest ) && isset( $manifest['warnings'] ) ) {
				// This process keeps the route bases of its first build, whose permalinks the nested WP-CLI process no longer has.
				$manifest['warnings'] = array_values(
					array_filter(
						$manifest['warnings'],
						static fn( array $warning ): bool => ! in_array( $warning['code'], array( 'unsupported_taxonomy_archive_link', 'unsupported_post_type_link' ), true )
					)
				);
				$content              = wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
			}
		} elseif ( str_ends_with( $relative_path, '.xml' ) ) {
			$document = new DOMDocument();
			if ( $document->loadXML( (string) $content, LIBXML_NONET | LIBXML_NOBLANKS ) ) {
				$xpath = new DOMXPath( $document );
				foreach ( $xpath->query( '//*[local-name()="pubDate" or local-name()="lastBuildDate" or local-name()="date" or local-name()="updated" or local-name()="lastmod"]' ) as $date_node ) {
					// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native camelCase nodeValue property.
					$date_node->nodeValue = 'STATICBERG_NORMALIZED_TIMESTAMP';
				}
				$content = (string) $document->saveXML();
			}
		}
		$snapshot[ $relative_path ] = hash( 'sha256', (string) $content );
	}
	ksort( $snapshot );

	return $snapshot;
}

/**
 * Packages output in as many steps as it takes, as the admin's build does.
 *
 * @param string $output_dir   Completed build output.
 * @param string $archive_path New ZIP.
 */
function staticberg_export_test_zip( string $output_dir, string $archive_path ): void {
	$offset = 0;
	do {
		$offset = OutputPackager::get_instance()->add_to_zip( $output_dir, $archive_path, $offset );
	} while ( null !== $offset );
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
		return staticberg_test_http_response(
			200,
			'truncated response',
			array(
				'content-type'   => 'text/html',
				'content-length' => (string) ( $limit + 1 ),
			)
		);
	};
	$output_directory = trailingslashit( sys_get_temp_dir() ) . 'staticberg-size-limit-' . wp_generate_password( 12, false );
	wp_mkdir_p( $output_directory );
	add_filter( 'pre_http_request', $filter, 10, 3 );
	$page_failed  = false;
	$asset_failed = false;
	try {
		try {
			\Staticberg\Build\Renderer::get_instance()->render_document( home_url( '/staticberg-oversized-page/' ) );
		} catch ( \Staticberg\Build\RenderException $exception ) {
			$page_failed = 'response_too_large' === $exception->get_error_code();
		}
		$collector = \Staticberg\Build\AssetCollector::get_instance();
		$assets    = new \Staticberg\Build\AssetQueue();
		$collector->enqueue_html( $assets, '<img src="' . esc_url( home_url( '/staticberg-oversized-asset.bin' ) ) . '">', home_url( '/' ), 'index.html' );
		$failure      = $collector->copy_next( $assets, home_url( '/' ), $output_directory );
		$asset_failed = 'asset_too_large' === ( $failure['code'] ?? '' );
	} finally {
		remove_filter( 'pre_http_request', $filter, 10 );
		\Staticberg\Source\SourceFilesystem::remove_tree( $output_directory );
	}
	staticberg_source_test_assert( $page_failed, 'An oversized rendered route response was not rejected.' );
	staticberg_source_test_assert( $asset_failed, 'An oversized local asset response was not rejected.' );
}

$uploads             = wp_upload_dir();
$fixture_root        = trailingslashit( $uploads['basedir'] ) . 'staticberg-export-e2e';
$fixture_url         = trailingslashit( $uploads['baseurl'] ) . 'staticberg-export-e2e';
$page_id             = 0;
$fixture_post_id     = 0;
$fixture_post_ids    = array();
$excluded_post_ids   = array();
$fixture_term_ids    = array();
$test_post_type_name = 'staticberg_book';
// Registered for the HTTP requests that render pages, which do not run this script.
$test_post_type_plugin        = WPMU_PLUGIN_DIR . '/staticberg-export-e2e.php';
$fixture_book_ids             = array();
$original_page_size           = (int) get_option( 'posts_per_page', 10 );
$original_permalink_structure = (string) get_option( 'permalink_structure' );
$original_show_on_front       = (string) get_option( 'show_on_front' );
$original_front_page_id       = (int) get_option( 'page_on_front' );
$original_posts_page_id       = (int) get_option( 'page_for_posts' );
$posts_page_id                = 0;
$output_dirs                  = array();
$archive_paths                = array();
$missing_feed_filter          = null;
$destination_urls             = array(
	'https://staticberg.example.test/',
	'https://staticberg.example.test/project/',
);

try {
	staticberg_export_test_assert_response_size_limits();
	update_option( 'posts_per_page', 2 );
	// The homepage pagination checks need a posts homepage, whatever the site currently uses.
	update_option( 'show_on_front', 'posts' );
	update_option( 'page_on_front', 0 );
	update_option( 'page_for_posts', 0 );
	$parent_category_id             = staticberg_export_test_create_term( 'Staticberg export parent', 'category' );
	$fixture_term_ids['category'][] = $parent_category_id;
	$child_category_id              = staticberg_export_test_create_term( 'Staticberg export child', 'category', $parent_category_id );
	$fixture_term_ids['category'][] = $child_category_id;
	$fixture_tag_id                 = staticberg_export_test_create_term( 'Staticberg export tag', 'post_tag' );
	$fixture_term_ids['post_tag'][] = $fixture_tag_id;
	$empty_category_id              = staticberg_export_test_create_term( 'Staticberg export empty', 'category' );
	$fixture_term_ids['category'][] = $empty_category_id;
	$empty_archive_renders          = false;
	try {
		\Staticberg\Build\Renderer::get_instance()->render_document( get_term_link( $empty_category_id, 'category' ) );
		$empty_archive_renders = true;
	} catch ( \Staticberg\Build\RenderException $exception ) {
		$empty_archive_renders = 'unexpected_status' !== $exception->get_error_code();
	}
	staticberg_source_test_assert( $empty_archive_renders, 'WordPress did not render the empty category archive successfully.' );
	staticberg_export_test_write_file(
		$test_post_type_plugin,
		"<?php\n"
		. "function staticberg_export_e2e_register() {\n"
		. "register_post_type( 'staticberg_book', array( 'public' => true, 'has_archive' => true, 'rewrite' => array( 'slug' => 'staticberg-books', 'with_front' => true ) ) );\n"
		. "register_taxonomy( 'staticberg_topic', array( 'post', 'staticberg_book' ), array( 'public' => true, 'rewrite' => array( 'slug' => 'staticberg-topics', 'with_front' => true ) ) );\n"
		// Terms of this one are asked for by taxonomy and term name when permalinks are plain.
		. "register_taxonomy( 'staticberg_shelf', 'staticberg_book', array( 'public' => true, 'query_var' => false ) );\n"
		// Public, but without pages of its own, so a link to it stays reported.
		. "register_taxonomy( 'staticberg_hidden', 'post', array( 'public' => true, 'publicly_queryable' => false, 'rewrite' => array( 'slug' => 'staticberg-hidden', 'with_front' => true ) ) );\n"
		. "}\n"
		. "add_action( 'init', 'staticberg_export_e2e_register' );\n"
		// A plugin's own archive page size, one below the site's setting.
		. "add_action( 'pre_get_posts', static function ( \$query ) { if ( \$query->is_main_query() && ( \$query->is_post_type_archive( 'staticberg_book' ) || \$query->is_tax( 'staticberg_topic' ) ) ) { \$query->set( 'posts_per_page', 1 ); } } );\n"
	);
	// This process discovers the pages, so it needs the types and the hook too.
	require_once $test_post_type_plugin;
	staticberg_export_e2e_register();
	flush_rewrite_rules( false );
	$topic_term_id                        = staticberg_export_test_create_term( 'Staticberg export topic', 'staticberg_topic' );
	$empty_topic_term_id                  = staticberg_export_test_create_term( 'Staticberg export quiet topic', 'staticberg_topic' );
	$shelf_term_id                        = staticberg_export_test_create_term( 'Staticberg export shelf', 'staticberg_shelf' );
	$fixture_term_ids['staticberg_topic'] = array( $topic_term_id, $empty_topic_term_id );
	$fixture_term_ids['staticberg_shelf'] = array( $shelf_term_id );
	// Three items make three archive pages at one per page; the draft must not be exported.
	foreach ( array( 'publish', 'publish', 'publish', 'draft' ) as $number => $book_status ) {
		$book_id = wp_insert_post(
			array(
				'post_title'  => 'Staticberg book ' . $number,
				'post_name'   => 'staticberg-book-' . $number,
				// A term archive can list equal dates either way round, so two builds would differ.
				'post_date'   => '2026-01-0' . ( $number + 1 ) . ' 00:00:00',
				'post_status' => $book_status,
				'post_type'   => $test_post_type_name,
			),
			true
		);
		staticberg_source_test_assert( ! is_wp_error( $book_id ), 'A custom post type fixture could not be created.' );
		$fixture_book_ids[] = (int) $book_id;
		wp_set_object_terms( (int) $book_id, array( $topic_term_id ), 'staticberg_topic' );
		wp_set_object_terms( (int) $book_id, array( $shelf_term_id ), 'staticberg_shelf' );
	}
	for ( $post_number = 1; $post_number <= 4; ++$post_number ) {
		$fixture_id = wp_insert_post(
			array(
				'post_title'   => 'Staticberg archive fixture ' . $post_number,
				'post_name'    => 'staticberg-archive-fixture-' . $post_number,
				'post_status'  => 'publish',
				'post_type'    => 'post',
				'post_date'    => gmdate( 'Y-m-d H:i:s', strtotime( '2026-01-01 00:00:00 UTC' ) + $post_number ),
				'post_content' => '<!-- wp:paragraph --><p>Archive pagination fixture.</p><!-- /wp:paragraph -->',
			),
			true
		);
		if ( is_wp_error( $fixture_id ) ) {
			throw new RuntimeException( 'An export archive fixture post could not be created.' );
		}
		$fixture_post_ids[] = (int) $fixture_id;
		wp_set_object_terms( (int) $fixture_id, array( $child_category_id ), 'category' );
		wp_set_object_terms( (int) $fixture_id, array( $fixture_tag_id ), 'post_tag' );
	}
	set_post_format( $fixture_post_ids[0], 'aside' );
	foreach (
		array(
			array( 'staticberg-private-draft', 'draft', '' ),
			array( 'staticberg-private-password', 'publish', 'fixture-password' ),
		) as $excluded_fixture
	) {
		$excluded_id = wp_insert_post(
			array(
				'post_title'    => $excluded_fixture[0],
				'post_name'     => $excluded_fixture[0],
				'post_status'   => $excluded_fixture[1],
				'post_type'     => 'post',
				'post_password' => $excluded_fixture[2],
			),
			true
		);
		if ( is_wp_error( $excluded_id ) ) {
			throw new RuntimeException( 'A private export integration post could not be created.' );
		}
		$excluded_post_ids[] = (int) $excluded_id;
	}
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
	staticberg_export_test_write_file( $fixture_root . '/downloads/brochure.pdf', '%PDF-1.4 plain link fixture' );

	// Keep a literal stylesheet link in content to exercise linked-asset discovery in the renderer.
	// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- This integration fixture tests static asset collection from rendered HTML rather than WordPress enqueue registration.
	$page_content = '<!-- wp:html --><link rel="stylesheet" href="' . esc_url( $fixture_url . '/css/main.css' ) . '"><link rel="manifest" href="' . esc_url( $fixture_url . '/manifest/site.webmanifest' ) . '"><link rel="alternate" type="application/rss+xml" href="' . esc_url( get_feed_link( 'rss' ) ) . '"><meta property="og:image" content="' . esc_url( $fixture_url . '/media/featured.svg' ) . '"><img src="' . esc_url( $fixture_url . '/media/page.svg' ) . '" alt="Export fixture"><div style="background-image:url(' . esc_url( $fixture_url . '/media/inline-attribute.svg' ) . ')"></div><style>.probe{background-image:url(/wp-content/uploads/staticberg-export-e2e/media/inline-block.svg)}</style><a href="../">Parent route</a><a href="' . esc_url( $fixture_url . '/downloads/guide.pdf' ) . '" download>Download</a><a href="' . esc_url( $fixture_url . '/downloads/brochure.pdf' ) . '">Brochure</a><a href="' . esc_url( get_permalink( end( $excluded_post_ids ) ) ) . '">Link to a protected post</a><!-- /wp:html -->';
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
	wp_update_post(
		array(
			'ID'           => $page_id,
			'post_content' => $page_content . '<!-- wp:html --><div class="wp-block-query-pagination"><a href="/?query-42-page=2">Unsupported Query Loop pagination</a></div><span class="post-page-numbers">1</span><form action="/" method="get"><input name="s"></form><link rel="alternate" type="application/json+oembed" href="/wp-json/oembed/1.0/embed"><a href="/?preview=true&amp;preview_id=1">Unsupported preview</a><a href="' . esc_url( get_author_posts_url( get_current_user_id() ) ) . '">Pretty author archive</a><a href="/?m=202601">Unsupported date archive</a><a href="' . esc_url( get_year_link( 2026 ) ) . '">Year archive</a><a href="' . esc_url( get_day_link( 2026, 1, 1 ) ) . '">Day archive</a><a href="' . esc_url( wp_login_url( home_url( '/' ) ) ) . '">Sign in</a><p class="post-nav-links">Pages: <span class="post-page-numbers current">1</span> <a class="post-page-numbers" href="' . esc_url( home_url( '/staticberg-export-e2e/2/' ) ) . '">2</a></p><a href="/wp-admin/">Unsupported admin link</a><a href="' . esc_url( rest_url() ) . '">REST link</a><a href="' . esc_url( get_term_link( $child_category_id, 'category' ) ) . '">Fixture category link</a><a href="' . esc_url( get_term_link( $topic_term_id, 'staticberg_topic' ) ) . '">Custom taxonomy with front</a><a href="' . esc_url( home_url( '/blog/staticberg-hidden/review-term/' ) ) . '">Taxonomy without pages</a><a href="' . esc_url( home_url( '/blog/staticberg-books/staticberg-book-0/' ) ) . '">Custom post type with front</a><!-- /wp:html -->',
		)
	);
	$failed_output_dir  = trailingslashit( sys_get_temp_dir() ) . 'staticberg-export-failure-' . wp_generate_password( 12, false );
	$failed_page_filter = static function ( $preempt, array $args, string $url ) {
		if ( '/staticberg-export-e2e/' !== wp_parse_url( $url, PHP_URL_PATH ) ) {
			return $preempt;
		}
		return staticberg_test_http_response( 404, 'Missing required route', array( 'content-type' => 'text/html' ) );
	};
	add_filter( 'pre_http_request', $failed_page_filter, 10, 3 );
	$failed_build_code = '';
	try {
		\Staticberg\Build\BuildService::get_instance()->build( $destination_urls[0], $failed_output_dir );
	} catch ( \Staticberg\Build\RenderException $exception ) {
		$failed_build_code = $exception->get_error_code();
	} finally {
		remove_filter( 'pre_http_request', $failed_page_filter, 10 );
	}
	staticberg_source_test_assert( 'unexpected_status' === $failed_build_code && ! file_exists( $failed_output_dir ), 'A failed required route did not fail and clean the partial output tree.' );
	$occupied_output_dir = trailingslashit( sys_get_temp_dir() ) . 'staticberg-export-occupied-' . wp_generate_password( 12, false );
	wp_mkdir_p( $occupied_output_dir );
	staticberg_export_test_write_file( $occupied_output_dir . '/keep.txt', 'existing user output' );
	$occupied_build_code = '';
	try {
		\Staticberg\Build\BuildService::get_instance()->build( $destination_urls[0], $occupied_output_dir );
	} catch ( \Staticberg\Build\RenderException $exception ) {
		$occupied_build_code = $exception->get_error_code();
	}
	staticberg_source_test_assert( 'invalid_output_path' === $occupied_build_code && is_file( $occupied_output_dir . '/keep.txt' ), 'A build collided with or removed an existing output directory.' );
	\Staticberg\Source\SourceFilesystem::remove_tree( $occupied_output_dir );

	$post_content    = '<!-- wp:html --><p>Staticberg feed integration fixture</p><img src="' . esc_url( $fixture_url . '/media/feed.svg' ) . '" alt="Feed image"><a href="' . esc_url( get_author_posts_url( get_current_user_id() ) ) . '">Author archive</a><!-- /wp:html --><!-- wp:post-comments-form /--><!-- wp:categories {"displayAsDropdown":true} /-->';
	$fixture_post_id = wp_insert_post(
		array(
			'post_title'     => 'Staticberg export integration post',
			'post_name'      => 'staticberg-export-e2e-post',
			'post_status'    => 'publish',
			'post_type'      => 'post',
			'post_content'   => $post_content,
			// The build must have a comment form to remove, whatever the site's template and comment default are.
			'comment_status' => 'open',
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
			return staticberg_test_http_response( 404, '', array( 'content-type' => 'application/rss+xml' ) );
		}
		return $preempt;
	};
	add_filter( 'pre_http_request', $missing_feed_filter, 10, 3 );
	foreach ( $destination_urls as $destination_url ) {
		$output_dir    = trailingslashit( sys_get_temp_dir() ) . 'staticberg-export-e2e-' . wp_generate_password( 12, false );
		$output_dirs[] = $output_dir;
		$result        = \Staticberg\Build\BuildService::get_instance()->build( $destination_url, $output_dir );
		if ( $destination_urls[0] === $destination_url ) {
			$archive_path    = trailingslashit( sys_get_temp_dir() ) . 'staticberg-export-e2e-' . wp_generate_password( 12, false ) . '.zip';
			$archive_paths[] = $archive_path;
			staticberg_export_test_zip( $output_dir, $archive_path );
			$archive = new ZipArchive();
			staticberg_source_test_assert( true === $archive->open( $archive_path ), 'The completed static output could not be opened as a ZIP.' );
			staticberg_source_test_assert( false !== $archive->locateName( 'index.html' ) && false !== $archive->locateName( '404.html' ) && false !== $archive->locateName( 'staticberg-manifest.json' ) && false !== $archive->locateName( 'feed.xml' ) && false !== $archive->locateName( 'wp-sitemap.xml' ), 'The static ZIP is missing core output files.' );
			$archive->close();
		}
		$page_path = 'staticberg-export-e2e/index.html';
		// Read only output files written by the build service under this test's private temp directory.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the generated feed from the test-owned build output.
		$feed = file_get_contents( $output_dir . '/feed.xml' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the generated page from the test-owned build output.
		$page_html = file_get_contents( $output_dir . '/' . $page_path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the homepage to verify private listing links are removed.
		$home_html = file_get_contents( $output_dir . '/index.html' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a generated pagination route from the test-owned build output.
		$home_page_two = file_get_contents( $output_dir . '/page/2/index.html' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the generated 404 route from the test-owned build output.
		$error_html = file_get_contents( $output_dir . '/404.html' );
		$css_path   = $output_dir . '/wp-content/uploads/staticberg-export-e2e/css/main.css';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the rewritten stylesheet from the test-owned build output.
		$css                 = file_get_contents( $css_path );
		$expected_base       = rtrim( $destination_url, '/' );
		$child_archive_path  = ( new \Staticberg\Build\RoutePlanner() )->plan( home_url( '/' ), array( get_term_link( $child_category_id, 'category' ) ) )[0]['path'];
		$parent_archive_path = ( new \Staticberg\Build\RoutePlanner() )->plan( home_url( '/' ), array( get_term_link( $parent_category_id, 'category' ) ) )[0]['path'];
		$tag_archive_path    = ( new \Staticberg\Build\RoutePlanner() )->plan( home_url( '/' ), array( get_term_link( $fixture_tag_id, 'post_tag' ) ) )[0]['path'];
		$empty_archive_path  = ( new \Staticberg\Build\RoutePlanner() )->plan( home_url( '/' ), array( get_term_link( $empty_category_id, 'category' ) ) )[0]['path'];
		$child_archive_base  = rtrim( substr( $child_archive_path, 0, -strlen( 'index.html' ) ), '/' );
		$parent_archive_base = rtrim( substr( $parent_archive_path, 0, -strlen( 'index.html' ) ), '/' );
		$tag_archive_base    = rtrim( substr( $tag_archive_path, 0, -strlen( 'index.html' ) ), '/' );
		$category_link_html  = \Staticberg\Build\UrlRewriter::get_instance()->rewrite_html( '<a href="' . esc_url( get_term_link( $child_category_id, 'category' ) ) . '">Category</a>', home_url( '/' ), $destination_url );
		$expected_home_query = new WP_Query(
			array(
				'post_type'           => 'post',
				'post_status'         => 'publish',
				'posts_per_page'      => 2,
				'fields'              => 'ids',
				'no_found_rows'       => false,
				'ignore_sticky_posts' => true,
				'has_password'        => false,
			)
		);
		$expected_home_pages = (int) $expected_home_query->max_num_pages;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a generated archive route from the test-owned build output.
		$child_page_two = file_get_contents( $output_dir . '/' . $child_archive_base . '/page/2/index.html' );

		staticberg_source_test_assert( in_array( 'index.html', $result['routes'], true ), 'The home route was not included.' );
		staticberg_source_test_assert( in_array( 'staticberg-export-e2e/index.html', $result['routes'], true ), 'The integration page route was not included.' );
		staticberg_source_test_assert( $expected_home_pages >= 3, 'The shared blog fixture did not exceed the configured posts-per-page limit.' );
		for ( $listing_page = 2; $listing_page <= $expected_home_pages; ++$listing_page ) {
			staticberg_source_test_assert( 1 === count( array_keys( $result['routes'], 'page/' . $listing_page . '/index.html', true ) ), 'A valid homepage pagination route was missing or duplicated.' );
		}
		staticberg_source_test_assert( ! in_array( 'page/' . ( $expected_home_pages + 1 ) . '/index.html', $result['routes'], true ), 'An out-of-range homepage pagination route was exported.' );
		staticberg_source_test_assert( in_array( $child_archive_base . '/page/2/index.html', $result['routes'], true ), 'A nested category archive or its valid pagination route was not exported.' );
		staticberg_source_test_assert( in_array( $parent_archive_base . '/index.html', $result['routes'], true ), 'A parent category archive containing descendant posts was omitted.' );
		staticberg_source_test_assert( in_array( $tag_archive_base . '/page/2/index.html', $result['routes'], true ), 'A populated tag archive pagination route was not exported.' );
		staticberg_source_test_assert( in_array( $empty_archive_path, $result['routes'], true ), 'An empty category archive returned by WordPress was not exported.' );
		staticberg_source_test_assert( is_string( $home_page_two ) && str_contains( $home_page_two, $expected_base . '/page/3/' ), 'Homepage pagination links were not rewritten to the destination path.' );
		staticberg_source_test_assert( is_string( $child_page_two ) && str_contains( $child_page_two, $expected_base . '/' . $child_archive_base . '/' ), 'Category archive links were not rewritten to the destination path.' );
		staticberg_source_test_assert( str_contains( $category_link_html, $expected_base . '/' . $child_archive_base . '/' ), 'A supported content-to-archive link did not resolve under the destination prefix.' );
		foreach ( $result['routes'] as $route_path ) {
			staticberg_source_test_assert( is_file( $output_dir . '/' . $route_path ), 'The build manifest lists a route that was not written: ' . $route_path );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the manifest from the test-owned build output.
		$manifest = json_decode( file_get_contents( $output_dir . '/staticberg-manifest.json' ), true );
		staticberg_source_test_assert( is_array( $manifest ) && $result['routes'] === $manifest['routes'], 'The route manifest does not match the completed build summary.' );
		foreach ( $manifest['assets'] as $asset_path ) {
			staticberg_source_test_assert( is_file( $output_dir . '/' . $asset_path ), 'The build manifest lists an asset that was not written: ' . $asset_path );
		}
		staticberg_source_test_assert( in_array( 'feed/index.html', $result['routes'], true ) && in_array( 'feed.xml', $result['routes'], true ), 'The default feed routes were not included.' );
		staticberg_source_test_assert( in_array( 'wp-sitemap.xml', $result['routes'], true ), 'The sitemap index route was not included.' );
		staticberg_source_test_assert( in_array( '404.html', $result['routes'], true ), 'The theme-rendered 404 route was not included.' );
		staticberg_source_test_assert( ! str_contains( implode( "\n", $result['routes'] ), 'staticberg-private-' ), 'A draft or password-protected post route was exported.' );
		staticberg_source_test_assert( ! in_array( 'feed-rss.xml', $result['routes'], true ), 'A feed endpoint that returned 404 was incorrectly listed as exported.' );
		staticberg_source_test_assert( ! empty( array_filter( $result['warnings'], static fn( array $warning ): bool => 'feed/rss/index.html' === $warning['route'] ) ), 'A missing optional feed was not reported in build warnings.' );
		staticberg_source_test_assert( is_string( $page_html ) && str_contains( $page_html, 'Export fixture' ), 'The integration page was not rendered.' );
		staticberg_source_test_assert( is_string( $page_html ) && str_contains( $page_html, $expected_base . '/wp-content/uploads/staticberg-export-e2e/downloads/guide.pdf' ), 'The downloadable PDF link was not rewritten for static output.' );
		staticberg_source_test_assert( is_string( $page_html ) && str_contains( $page_html, 'href="' . $expected_base . '/"' ), 'A parent-relative link escaped or lost the destination prefix.' );
		staticberg_source_test_assert( is_string( $page_html ) && ! str_contains( $page_html, 'feed-rss.xml' ), 'A feed discovery link remained for an endpoint that returned 404.' );
		staticberg_source_test_assert( is_string( $page_html ) && str_contains( $page_html, $expected_base . '/wp-content/uploads/staticberg-export-e2e/media/inline-attribute.svg' ), 'The inline style attribute URL was not rewritten.' );
		staticberg_source_test_assert( is_string( $page_html ) && str_contains( $page_html, $expected_base . '/wp-content/uploads/staticberg-export-e2e/media/inline-block.svg' ), 'The inline style block URL was not rewritten.' );
		staticberg_source_test_assert( is_string( $page_html ) && ! str_contains( $page_html, untrailingslashit( home_url( '/' ) ) ), 'The rendered page still contains the source-site origin.' );
		staticberg_source_test_assert( is_string( $page_html ) && ! str_contains( strtolower( $page_html ), strtolower( rawurlencode( untrailingslashit( home_url( '/' ) ) ) ) ), 'The rendered page still contains an encoded source-site origin.' );
		staticberg_source_test_assert( is_string( $error_html ) && str_contains( $error_html, '<html' ) && ! str_contains( $error_html, untrailingslashit( home_url( '/' ) ) ), 'The generated 404 page is missing or retains the authoring-site origin.' );
		staticberg_source_test_assert( ! empty( array_filter( $result['warnings'], static fn( array $warning ): bool => 'unsupported_independent_pagination' === $warning['code'] && $page_path === $warning['route'] ) ), 'An independently paginated Query Loop did not produce an actionable build warning.' );
		staticberg_source_test_assert( empty( array_filter( $result['warnings'], static fn( array $warning ): bool => 'unsupported_independent_pagination' === $warning['code'] && in_array( $warning['route'], array( 'index.html', 'page/2/index.html', $child_archive_base . '/index.html' ), true ) ) ), 'Supported main-query pagination produced an independent-pagination warning.' );
		staticberg_source_test_assert( ! empty( array_filter( $result['warnings'], static fn( array $warning ): bool => 'unsupported_multipage_content' === $warning['code'] && $page_path === $warning['route'] ) ), 'Multipage content did not produce an actionable build warning.' );
		staticberg_source_test_assert( ! empty( array_filter( $result['warnings'], static fn( array $warning ): bool => 'unsupported_search_link' === $warning['code'] && $page_path === $warning['route'] ) ), 'An unsupported search link did not produce a build warning.' );
		staticberg_source_test_assert( ! empty( array_filter( $result['warnings'], static fn( array $warning ): bool => 'unsupported_preview_link' === $warning['code'] && $page_path === $warning['route'] ) ), 'A preview link did not produce a build warning.' );
		staticberg_source_test_assert( ! empty( array_filter( $result['warnings'], static fn( array $warning ): bool => 'author_archive_link_removed' === $warning['code'] && $page_path === $warning['route'] ) ), 'Removing an author archive link was not reported.' );
		staticberg_source_test_assert( is_string( $page_html ) && str_contains( $page_html, 'Pretty author archive' ) && ! str_contains( $page_html, '>Pretty author archive</a>' ), 'An author archive link was not replaced by its text.' );
		staticberg_source_test_assert( ! empty( array_filter( $result['warnings'], static fn( array $warning ): bool => 'date_archive_link_removed' === $warning['code'] && $page_path === $warning['route'] ) ), 'Removing a date archive link was not reported.' );
		foreach ( array( 'Unsupported date archive', 'Year archive', 'Day archive', 'Sign in' ) as $removed_link ) {
			staticberg_source_test_assert( is_string( $page_html ) && str_contains( $page_html, $removed_link ) && ! str_contains( $page_html, '>' . $removed_link . '</a>' ), 'A link was not replaced by its text: ' . $removed_link );
		}
		staticberg_source_test_assert( is_string( $page_html ) && ! str_contains( $page_html, 'post-page-numbers' ) && ! str_contains( $page_html, 'post-nav-links' ), 'The page numbers of a paginated post were not removed.' );
		staticberg_source_test_assert( ! empty( array_filter( $result['warnings'], static fn( array $warning ): bool => 'admin_link_removed' === $warning['code'] && $page_path === $warning['route'] ) ), 'Removing an admin link was not reported.' );
		staticberg_source_test_assert( is_string( $page_html ) && str_contains( $page_html, 'Unsupported admin link' ) && ! str_contains( $page_html, '>Unsupported admin link</a>' ), 'An admin link was not replaced by its text.' );
		staticberg_source_test_assert( ! empty( array_filter( $result['warnings'], static fn( array $warning ): bool => 'unsupported_rest_link' === $warning['code'] && $page_path === $warning['route'] && '/wp-json/' === ( $warning['target'] ?? '' ) ) ), 'A REST API link was not reported with its address.' );
		staticberg_source_test_assert( is_string( $page_html ) && ! str_contains( $page_html, 'api.w.org' ) && ! str_contains( $page_html, 'EditURI' ) && ! str_contains( $page_html, 'oembed' ), 'A page still advertises the REST API, oEmbed, or XML-RPC.' );
		// The one visible REST link is all that is left to say about these endpoints.
		staticberg_source_test_assert( empty( array_filter( $result['warnings'], static fn( array $warning ): bool => 'unsupported_internal_route_link' === $warning['code'] && preg_match( '/[?&](?:ver|query-42-page)=/', (string) ( $warning['target'] ?? '' ) ) ) ), 'A versioned file or a Query Loop page number was reported as an unsupported route.' );
		staticberg_source_test_assert( 1 === count( array_filter( $result['warnings'], static fn( array $warning ): bool => in_array( $warning['code'], array( 'unsupported_rest_link', 'unsupported_internal_route_link' ), true ) && $page_path === $warning['route'] && str_contains( (string) ( $warning['target'] ?? '' ), 'wp-json' ) ) ), 'Discovery links still produce warnings.' );
		$taxonomy_warnings = array_values( array_filter( $result['warnings'], static fn( array $warning ): bool => 'unsupported_taxonomy_archive_link' === $warning['code'] && $page_path === $warning['route'] ) );
		staticberg_source_test_assert( 1 === count( $taxonomy_warnings ) && str_contains( (string) $taxonomy_warnings[0]['target'], 'staticberg-hidden' ), 'Only the link to a taxonomy without pages should be reported: ' . wp_json_encode( $taxonomy_warnings ) );
		// Three books at the topic's own one per page, and a term with nothing in it.
		foreach ( array( 'blog/staticberg-topics/staticberg-export-topic', 'blog/staticberg-topics/staticberg-export-topic/page/3', 'blog/staticberg-topics/staticberg-export-quiet-topic' ) as $topic_path ) {
			staticberg_source_test_assert( in_array( $topic_path . '/index.html', $result['routes'], true ), 'A custom taxonomy archive page was not exported: ' . $topic_path );
		}
		staticberg_source_test_assert( ! in_array( 'blog/staticberg-topics/staticberg-export-topic/page/4/index.html', $result['routes'], true ), 'A custom taxonomy archive got a page it does not have.' );
		staticberg_source_test_assert( is_string( $page_html ) && str_contains( $page_html, 'href="' . $expected_base . '/blog/staticberg-topics/staticberg-export-topic/"' ), 'A link to a custom taxonomy archive was not rewritten.' );
		foreach ( array( 'staticberg-book-0', 'staticberg-book-2', '', 'page/2', 'page/3' ) as $book_path ) {
			$book_route = ltrim( 'blog/staticberg-books/' . $book_path, '/' );
			staticberg_source_test_assert( in_array( rtrim( $book_route, '/' ) . '/index.html', $result['routes'], true ), 'A custom post type item or archive page was not exported: ' . $book_route );
		}
		staticberg_source_test_assert( ! in_array( 'blog/staticberg-books/staticberg-book-3/index.html', $result['routes'], true ), 'A draft custom post type item was exported.' );
		staticberg_source_test_assert( is_string( $page_html ) && str_contains( $page_html, 'href="' . $expected_base . '/blog/staticberg-books/staticberg-book-0/"' ), 'A link to a custom post type item was not rewritten.' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the generated custom post type sitemap from the test-owned build output.
		$book_sitemap = file_get_contents( $output_dir . '/wp-sitemap-posts-staticberg_book-1.xml' );
		staticberg_source_test_assert( is_string( $book_sitemap ) && str_contains( $book_sitemap, $expected_base . '/blog/staticberg-books/staticberg-book-0/' ), 'The custom post type sitemap was not exported.' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the generated post sitemap from the test-owned build output.
		$post_sitemap = file_get_contents( $output_dir . '/wp-sitemap-posts-post-1.xml' );
		staticberg_source_test_assert( is_string( $post_sitemap ) && str_contains( $post_sitemap, 'staticberg-export-e2e-post' ) && ! str_contains( $post_sitemap, 'staticberg-private-password' ), 'The post sitemap lists a password-protected post.' );
		staticberg_source_test_assert( is_string( $home_html ) && ! str_contains( $home_html, 'href="' . $expected_base . '/blog/staticberg-private-' ), 'The homepage links to a draft or password-protected route.' );
		// WordPress lists protected posts by title, so neither listings nor feeds may mention one.
		staticberg_source_test_assert( is_string( $home_html ) && is_string( $feed ) && ! str_contains( $home_html . $feed, 'staticberg-private-password' ), 'A password-protected post is named in a listing or feed.' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the generated post from the test-owned build output.
		$post_html = file_get_contents( $output_dir . '/blog/staticberg-export-e2e-post/index.html' );
		staticberg_source_test_assert( is_string( $post_html ) && ! str_contains( $post_html, 'wp-comments-post.php' ) && ! str_contains( $post_html, 'comment-reply.min.js' ), 'A comment form or its script was published.' );
		staticberg_source_test_assert( ! empty( array_filter( $result['warnings'], static fn( array $warning ): bool => 'comment_form_removed' === $warning['code'] && 'blog/staticberg-export-e2e-post/index.html' === $warning['route'] ) ), 'Removing a comment form was not reported.' );
		staticberg_source_test_assert( ! str_contains( $post_html, '<select' ), 'A categories dropdown was published.' );
		staticberg_source_test_assert( ! empty( array_filter( $result['warnings'], static fn( array $warning ): bool => 'category_dropdown_removed' === $warning['code'] && 'blog/staticberg-export-e2e-post/index.html' === $warning['route'] ) ), 'Removing a categories dropdown was not reported.' );
		staticberg_source_test_assert( ! empty( array_filter( $result['warnings'], static fn( array $warning ): bool => 'unexported_internal_route_link' === $warning['code'] && $page_path === $warning['route'] ) ), 'An unexported private post link was not diagnosed.' );
		staticberg_source_test_assert( is_file( $output_dir . '/wp-content/uploads/staticberg-export-e2e/downloads/guide.pdf' ), 'The downloadable PDF was not copied.' );
		staticberg_source_test_assert( is_file( $output_dir . '/wp-content/uploads/staticberg-export-e2e/downloads/brochure.pdf' ), 'A plain link to an uploaded file did not copy it.' );
		staticberg_source_test_assert( is_file( $output_dir . '/wp-content/uploads/staticberg-export-e2e/media/inline-attribute.svg' ), 'An inline style attribute dependency was not copied.' );
		staticberg_source_test_assert( is_file( $output_dir . '/wp-content/uploads/staticberg-export-e2e/media/inline-block.svg' ), 'An inline style block dependency was not copied.' );
		staticberg_source_test_assert( is_string( $feed ) && str_contains( $feed, $expected_base . '/wp-content/uploads/staticberg-export-e2e/media/feed.svg' ), 'The feed image URL was not rewritten for static output.' );
		staticberg_source_test_assert( is_string( $feed ) && ! str_contains( $feed, 'staticberg-private-' ), 'The feed contains a draft or password-protected post.' );
		staticberg_source_test_assert( is_string( $feed ) && ! str_contains( $feed, untrailingslashit( home_url( '/' ) ) ) && ! str_contains( $feed, 'localhost:8888' ), 'The feed retains an authoring origin in XML metadata.' );
		foreach ( glob( $output_dir . '/*.xml' ) as $xml_path ) {
			staticberg_export_test_assert_xml( $xml_path, 'A generated feed or sitemap document is not well-formed XML.' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read XML documents from this integration test's build output.
			$xml_content = file_get_contents( $xml_path );
			staticberg_source_test_assert( is_string( $xml_content ) && ! str_contains( $xml_content, 'staticberg-private-' ) && ! str_contains( $xml_content, untrailingslashit( home_url( '/' ) ) ) && ! str_contains( $xml_content, 'localhost:8888' ), 'A feed or sitemap exposes private content or an authoring origin: ' . basename( $xml_path ) );
		}
		staticberg_source_test_assert( is_file( $output_dir . '/wp-content/uploads/staticberg-export-e2e/css/nested/theme.css' ), 'An imported stylesheet was not copied.' );
		staticberg_source_test_assert( is_file( $output_dir . '/wp-content/uploads/staticberg-export-e2e/css/images/background.svg' ), 'A CSS background image was not copied.' );
		staticberg_source_test_assert( is_file( $output_dir . '/wp-content/uploads/staticberg-export-e2e/fonts/site.woff2' ), 'A nested CSS font was not copied.' );
		staticberg_source_test_assert( is_string( $css ) && str_contains( $css, $expected_base . '/wp-content/uploads/staticberg-export-e2e/media/featured.svg' ), 'An absolute CSS asset URL was not rewritten.' );
		staticberg_source_test_assert( is_string( $css ) && ! str_contains( $css, untrailingslashit( home_url( '/' ) ) ), 'The copied stylesheet still contains the source-site origin.' );
		staticberg_source_test_assert( is_file( $output_dir . '/wp-content/uploads/staticberg-export-e2e/manifest/icons/app.svg' ), 'A web manifest icon was not copied.' );
		staticberg_source_test_assert( is_file( $output_dir . '/wp-sitemap.xml' ), 'The WordPress sitemap index was not exported.' );
		staticberg_export_test_assert_xml( $output_dir . '/wp-sitemap.xml', 'The generated sitemap index is not well-formed XML.' );
		staticberg_export_test_assert_xml( $output_dir . '/feed.xml', 'The generated RSS feed is not well-formed XML.' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the sitemap index from the test-owned build output.
		$sitemap = file_get_contents( $output_dir . '/wp-sitemap.xml' );
		staticberg_source_test_assert( is_string( $sitemap ) && ! str_contains( $sitemap, untrailingslashit( home_url( '/' ) ) ), 'The sitemap index still advertises the authoring URL.' );
		foreach ( array( 'category', 'post_tag', 'staticberg_topic' ) as $taxonomy_name ) {
			staticberg_source_test_assert( is_string( $sitemap ) && str_contains( $sitemap, 'wp-sitemap-taxonomies-' . $taxonomy_name . '-1.xml' ), 'The sitemap index lacks the sitemap of a taxonomy: ' . $taxonomy_name );
		}
		// A post has a format, but formats have no exported pages.
		staticberg_source_test_assert( is_string( $sitemap ) && ! str_contains( $sitemap, 'post_format' ), 'The sitemap index advertises a taxonomy without exported pages.' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the generated taxonomy sitemap from the test-owned build output.
		$topic_sitemap = file_get_contents( $output_dir . '/wp-sitemap-taxonomies-staticberg_topic-1.xml' );
		staticberg_source_test_assert( is_string( $topic_sitemap ) && str_contains( $topic_sitemap, $expected_base . '/blog/staticberg-topics/staticberg-export-topic/' ), 'The custom taxonomy sitemap does not list its term.' );
		staticberg_source_test_assert( empty( array_filter( $result['warnings'], static fn( array $warning ): bool => 'unsupported_sitemap_urls_filtered' === $warning['code'] && str_starts_with( $warning['route'], 'wp-sitemap-taxonomies-' ) ) ), 'A taxonomy sitemap listed a page the build does not have.' );
		$sitemap_document = new DOMDocument();
		$sitemap_document->load( $output_dir . '/wp-sitemap.xml', LIBXML_NONET | LIBXML_NOBLANKS );
		$sitemap_xpath = new DOMXPath( $sitemap_document );
		foreach ( $sitemap_xpath->query( '//*[local-name()="loc"]' ) as $sitemap_location ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native camelCase textContent property.
			$sitemap_child = trim( $sitemap_location->textContent );
			$child_path    = ( new \Staticberg\Build\RoutePlanner() )->plan( $destination_url, array( $sitemap_child ) )[0]['path'];
			staticberg_source_test_assert( is_file( $output_dir . '/' . $child_path ), 'A sitemap index entry does not resolve to an exported child sitemap.' );
			staticberg_export_test_assert_xml( $output_dir . '/' . $child_path, 'A child sitemap is not well-formed XML.' );
			$child_document = new DOMDocument();
			$child_document->load( $output_dir . '/' . $child_path, LIBXML_NONET | LIBXML_NOBLANKS );
			$child_xpath = new DOMXPath( $child_document );
			foreach ( $child_xpath->query( '//*[local-name()="url"]/*[local-name()="loc"]' ) as $public_location ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native camelCase textContent property.
				$public_url  = trim( $public_location->textContent );
				$public_path = ( new \Staticberg\Build\RoutePlanner() )->plan( $destination_url, array( $public_url ) )[0]['path'];
				staticberg_source_test_assert( in_array( $public_path, $result['routes'], true ), 'A sitemap URL points to a route absent from the static package: ' . $public_url . ' => ' . $public_path );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read robots.txt from the test-owned build output.
		$robots = file_get_contents( $output_dir . '/robots.txt' );
		staticberg_source_test_assert( is_file( $output_dir . '/robots.txt' ) && str_contains( (string) $robots, $expected_base . '/wp-sitemap.xml' ), 'robots.txt does not reference the static sitemap.' );
		staticberg_source_test_assert( is_file( $output_dir . '/feed/index.html' ) && is_file( $output_dir . '/feed.xml' ), 'The WordPress post feed endpoints were not exported.' );
	}
	$missing_sitemap_filter = static function ( $preempt, array $args, string $url ) {
		if ( '/wp-sitemap.xml' !== wp_parse_url( $url, PHP_URL_PATH ) ) {
			return $preempt;
		}
		return staticberg_test_http_response( 404, '', array( 'content-type' => 'application/xml' ) );
	};
	$missing_sitemap_output = trailingslashit( sys_get_temp_dir() ) . 'staticberg-export-optional-sitemap-' . wp_generate_password( 12, false );
	$output_dirs[]          = $missing_sitemap_output;
	add_filter( 'pre_http_request', $missing_sitemap_filter, 10, 3 );
	try {
		$without_sitemap = \Staticberg\Build\BuildService::get_instance()->build( $destination_urls[0], $missing_sitemap_output );
	} finally {
		remove_filter( 'pre_http_request', $missing_sitemap_filter, 10 );
	}
	staticberg_source_test_assert( ! in_array( 'wp-sitemap.xml', $without_sitemap['routes'], true ), 'An unavailable optional sitemap was listed as exported.' );
	staticberg_source_test_assert( ! empty( array_filter( $without_sitemap['warnings'], static fn( array $warning ): bool => 'optional_route_not_found' === $warning['code'] && 'wp-sitemap.xml' === $warning['route'] ) ), 'An unavailable optional sitemap did not produce a route warning.' );

	global $wp_rewrite;
	$query_mapper = new \Staticberg\Build\QueryRouteMapper();
	foreach ( array( '/blog/%postname%/', '/%year%/%monthnum%/%postname%/', '/index.php/%postname%/', '/%post_id%/' ) as $permalink_structure ) {
		$wp_rewrite->set_permalink_structure( $permalink_structure );
		foreach ( array( $fixture_post_ids[0], $page_id ) as $object_id ) {
			$object_url  = get_permalink( $object_id );
			$object_path = ( new \Staticberg\Build\RoutePlanner() )->plan( home_url( '/' ), array( $object_url ) )[0]['path'];
			$expected    = rtrim( substr( $object_path, 0, -strlen( 'index.html' ) ), '/' );
			$mapped      = $query_mapper->map( array( 'p' => $object_id ) );
			staticberg_source_test_assert( $expected === $mapped, 'A query-style shortlink did not map through the configured WordPress permalink structure.' );
		}
		foreach ( array(
			array(
				'cat'      => $child_category_id,
				'term'     => $child_category_id,
				'taxonomy' => 'category',
			),
			array(
				'tag_id'   => $fixture_tag_id,
				'term'     => $fixture_tag_id,
				'taxonomy' => 'post_tag',
			),
		) as $term_query ) {
			$term_url    = get_term_link( $term_query['term'], $term_query['taxonomy'] );
			$term_path   = ( new \Staticberg\Build\RoutePlanner() )->plan( home_url( '/' ), array( $term_url ) )[0]['path'];
			$term_expect = rtrim( substr( $term_path, 0, -strlen( 'index.html' ) ), '/' );
			staticberg_source_test_assert( $term_expect === $query_mapper->map( array_intersect_key( $term_query, array_flip( array( 'cat', 'tag_id' ) ) ) ), 'A query-style taxonomy link did not use WordPress\'s configured rewrite base.' );
		}
	}
	$wp_rewrite->set_permalink_structure( $original_permalink_structure );
	$posts_page_id = wp_insert_post(
		array(
			'post_title'  => 'Staticberg Posts Page Fixture',
			'post_name'   => 'staticberg-posts-page-fixture',
			'post_status' => 'publish',
			'post_type'   => 'page',
		),
		true
	);
	if ( is_wp_error( $posts_page_id ) ) {
		throw new RuntimeException( 'The configured posts page fixture could not be created.' );
	}
	update_option( 'show_on_front', 'page' );
	update_option( 'page_on_front', $page_id );
	update_option( 'page_for_posts', (int) $posts_page_id );
	$wp_rewrite->set_permalink_structure( '' );
	staticberg_source_test_assert( '' === $query_mapper->map( array( 'page_id' => $page_id ) ), 'A plain-permalink shortlink to the configured front page did not map to the homepage.' );
	staticberg_source_test_assert( '' === $query_mapper->map( array( 'p' => $page_id ) ), 'A plain-permalink post-ID shortlink to the configured front page did not map to the homepage.' );
	$wp_rewrite->set_permalink_structure( $original_permalink_structure );
	$posts_page_output = trailingslashit( sys_get_temp_dir() ) . 'staticberg-export-posts-page-' . wp_generate_password( 12, false );
	$output_dirs[]     = $posts_page_output;
	$posts_page_result = \Staticberg\Build\BuildService::get_instance()->build( $destination_urls[0], $posts_page_output );
	$posts_page_route  = ( new \Staticberg\Build\RoutePlanner() )->plan( home_url( '/' ), array( get_permalink( $posts_page_id ) ) )[0]['path'];
	$posts_page_base   = rtrim( substr( $posts_page_route, 0, -strlen( 'index.html' ) ), '/' );
	staticberg_source_test_assert( in_array( $posts_page_route, $posts_page_result['routes'], true ), 'The configured posts page route was not exported.' );
	staticberg_source_test_assert( in_array( $posts_page_base . '/page/2/index.html', $posts_page_result['routes'], true ), 'Pagination for the configured posts page was not discovered.' );
	update_option( 'show_on_front', 'posts' );
	update_option( 'page_on_front', 0 );
	update_option( 'page_for_posts', 0 );
	$wp_rewrite->set_permalink_structure( '' );
	// WordPress stores these slugs percent-encoded, and plain permalinks leave the build to name the folders from them.
	$non_latin_post_id = wp_insert_post(
		array(
			'post_title'  => 'Staticberg परीक्षण',
			'post_status' => 'publish',
			'post_type'   => 'post',
		),
		true
	);
	if ( is_wp_error( $non_latin_post_id ) ) {
		throw new RuntimeException( 'A non-Latin export fixture post could not be created.' );
	}
	$fixture_post_ids[]             = $non_latin_post_id;
	$non_latin_tag_id               = staticberg_export_test_create_term( 'Staticberg 日本', 'post_tag' );
	$fixture_term_ids['post_tag'][] = $non_latin_tag_id;
	wp_set_post_terms( $non_latin_post_id, array( $non_latin_tag_id ), 'post_tag' );
	wp_update_post(
		array(
			'ID'           => $page_id,
			'post_content' => get_post_field( 'post_content', $page_id ) . '<!-- wp:html --><a href="' . esc_url( get_term_link( $child_category_id, 'category' ) ) . '">Query-style category link</a><a href="?p=' . (int) $fixture_post_ids[0] . '">Relative query-only post shortlink</a><a href="' . esc_url( get_permalink( $non_latin_post_id ) ) . '">Non-Latin post</a><a href="' . esc_url( get_term_link( $topic_term_id, 'staticberg_topic' ) ) . '">Query-style topic link</a><a href="' . esc_url( get_term_link( $shelf_term_id, 'staticberg_shelf' ) ) . '">Query-style shelf link</a><!-- /wp:html -->',
		)
	);
	$plain_output_dir = trailingslashit( sys_get_temp_dir() ) . 'staticberg-export-query-permalinks-' . wp_generate_password( 12, false );
	$output_dirs[]    = $plain_output_dir;
	$plain_result     = \Staticberg\Build\BuildService::get_instance()->build( $destination_urls[1], $plain_output_dir );
	$plain_category   = ( new \Staticberg\Build\QueryRouteMapper() )->map( array( 'cat' => $child_category_id ) );
	$plain_tag        = ( new \Staticberg\Build\QueryRouteMapper() )->map( array( 'tag_id' => $fixture_tag_id ) );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the generated fixture page from the test-owned build output.
	$plain_page_html = file_get_contents( $plain_output_dir . '/staticberg-export-e2e/index.html' );
	staticberg_source_test_assert( is_string( $plain_category ) && in_array( $plain_category . '/page/2/index.html', $plain_result['routes'], true ), 'Query-style nested category pagination was not mapped to static paths.' );
	staticberg_source_test_assert( is_string( $plain_tag ) && in_array( $plain_tag . '/page/2/index.html', $plain_result['routes'], true ), 'Query-style tag pagination was not mapped to static paths.' );
	staticberg_source_test_assert( in_array( 'staticberg-archive-fixture-1/index.html', $plain_result['routes'], true ), 'A query-style post permalink was not mapped to a static path.' );
	staticberg_source_test_assert( in_array( 'robots.txt', $plain_result['routes'], true ) && in_array( '404.html', $plain_result['routes'], true ), 'A plain-permalink build did not include robots.txt and the 404 page.' );
	$plain_page_route = ( new \Staticberg\Build\RoutePlanner() )->plan( home_url( '/' ), array( get_permalink( $page_id ) ) )[0]['path'];
	$plain_post_route = ( new \Staticberg\Build\RoutePlanner() )->plan( home_url( '/' ), array( get_permalink( $fixture_post_ids[0] ) ) )[0]['path'];
	staticberg_source_test_assert( in_array( $plain_page_route, $plain_result['routes'], true ), 'A query-style page permalink was not mapped to a static path.' );
	staticberg_source_test_assert( in_array( $plain_post_route, $plain_result['routes'], true ), 'A query-style post permalink was not mapped to a static path.' );
	$plain_page_relative = rtrim( substr( $plain_page_route, 0, -strlen( 'index.html' ) ), '/' );
	$plain_post_relative = rtrim( substr( $plain_post_route, 0, -strlen( 'index.html' ) ), '/' );
	staticberg_source_test_assert( is_string( $plain_page_html ) && str_contains( $plain_page_html, 'href="' . rtrim( $destination_urls[1], '/' ) . '/' . $plain_page_relative . '/"' ), 'A page shortlink was not rewritten to the query-style page route.' );
	staticberg_source_test_assert( is_string( $plain_page_html ) && str_contains( $plain_page_html, 'href="' . rtrim( $destination_urls[1], '/' ) . '/' . $plain_post_relative . '/"' ), 'A relative query-only post shortlink was not rewritten to its static route.' );
	staticberg_source_test_assert( is_string( $plain_page_html ) && str_contains( $plain_page_html, rtrim( $destination_urls[1], '/' ) . '/' . $plain_category . '/' ), 'A query-style category link was not rewritten to its static archive route.' );
	staticberg_source_test_assert( is_file( $plain_output_dir . '/staticberg-परीक्षण/index.html' ) && is_file( $plain_output_dir . '/tag/staticberg-日本/index.html' ), 'A non-Latin slug did not become a readable folder name.' );
	staticberg_source_test_assert( is_string( $plain_page_html ) && str_contains( $plain_page_html, rtrim( $destination_urls[1], '/' ) . '/' . rawurlencode( 'staticberg-परीक्षण' ) . '/"' ), 'A link to a non-Latin post was not rewritten to its percent-encoded route.' );
	foreach ( array( 'staticberg_book/staticberg-book-0', 'staticberg_book', 'staticberg_book/page/2' ) as $plain_book_route ) {
		staticberg_source_test_assert( in_array( $plain_book_route . '/index.html', $plain_result['routes'], true ), 'A query-style custom post type address was not mapped to a static path: ' . $plain_book_route );
	}
	foreach ( array( 'staticberg_topic/staticberg-export-topic', 'staticberg_topic/staticberg-export-topic/page/3', 'staticberg_shelf/staticberg-export-shelf', 'staticberg_shelf/staticberg-export-shelf/page/2' ) as $plain_term_route ) {
		staticberg_source_test_assert( in_array( $plain_term_route . '/index.html', $plain_result['routes'], true ), 'A query-style custom taxonomy address was not mapped to a static path: ' . $plain_term_route );
	}
	foreach ( array( 'staticberg_topic/staticberg-export-topic', 'staticberg_shelf/staticberg-export-shelf' ) as $plain_term_path ) {
		staticberg_source_test_assert( str_contains( $plain_page_html, rtrim( $destination_urls[1], '/' ) . '/' . $plain_term_path . '/' ), 'A query-style custom taxonomy link was not rewritten: ' . $plain_term_path );
	}
	$last_tag_id = 0;
	for ( $term_number = 1; $term_number <= 101; ++$term_number ) {
		$last_tag_id                    = staticberg_export_test_create_term( 'Staticberg batch tag ' . $term_number, 'post_tag' );
		$fixture_term_ids['post_tag'][] = $last_tag_id;
	}
	update_option( 'posts_per_page', -1 );
	$unlimited_output = trailingslashit( sys_get_temp_dir() ) . 'staticberg-export-unlimited-' . wp_generate_password( 12, false );
	$output_dirs[]    = $unlimited_output;
	$unlimited_result = \Staticberg\Build\BuildService::get_instance()->build( $destination_urls[0], $unlimited_output );
	staticberg_source_test_assert( ! in_array( 'page/2/index.html', $unlimited_result['routes'], true ), 'A non-positive posts-per-page setting generated unnecessary homepage pagination.' );
	$last_tag_route = ( new \Staticberg\Build\RoutePlanner() )->plan( home_url( '/' ), array( get_term_link( $last_tag_id, 'post_tag' ) ) )[0]['path'];
	staticberg_source_test_assert( in_array( $last_tag_route, $unlimited_result['routes'], true ), 'A taxonomy archive beyond the first term batch was not exported.' );
	$parity_archive  = trailingslashit( sys_get_temp_dir() ) . 'staticberg-export-parity-' . wp_generate_password( 12, false ) . '.zip';
	$archive_paths[] = $parity_archive;
	staticberg_export_test_zip( $unlimited_output, $parity_archive );
	$packaged_service_output = trailingslashit( sys_get_temp_dir() ) . 'staticberg-export-parity-unpacked-' . wp_generate_password( 12, false );
	$output_dirs[]           = $packaged_service_output;
	$parity_zip              = new ZipArchive();
	staticberg_source_test_assert( true === $parity_zip->open( $parity_archive ), 'The admin-equivalent service output could not be opened as a ZIP.' );
	staticberg_source_test_assert( $parity_zip->extractTo( $packaged_service_output ), 'The admin-equivalent service ZIP could not be extracted for parity comparison.' );
	$parity_zip->close();
	$cli_output    = trailingslashit( sys_get_temp_dir() ) . 'staticberg-export-cli-' . wp_generate_password( 12, false );
	$output_dirs[] = $cli_output;
	// The fixtures hold unsupported and stale links on purpose, so this comparison skips the output check.
	$cli_result = WP_CLI::runcommand(
		'staticberg build --skip-validation --destination=' . escapeshellarg( $destination_urls[0] ) . ' --output=' . escapeshellarg( $cli_output ),
		array(
			'return'     => 'all',
			'exit_error' => false,
		)
	);
	staticberg_source_test_assert( 0 === $cli_result->return_code, 'The WP-CLI build failed: ' . $cli_result->stdout . $cli_result->stderr );
	staticberg_source_test_assert( 0 === $cli_result->return_code && str_contains( $cli_result->stdout, 'Exported ' ) && is_file( $cli_output . '/staticberg-manifest.json' ), 'The WP-CLI build command did not invoke the shared build service successfully.' );
	// The admin adapter packages this same service output; compare its extracted normalized files with the CLI build.
	$service_snapshot = staticberg_export_test_snapshot( $packaged_service_output );
	$cli_snapshot     = staticberg_export_test_snapshot( $cli_output );
	$differing_files  = array_unique( array_merge( array_keys( array_diff_assoc( $service_snapshot, $cli_snapshot ) ), array_keys( array_diff_assoc( $cli_snapshot, $service_snapshot ) ) ) );
	staticberg_source_test_assert( $service_snapshot === $cli_snapshot, 'The shared-service and CLI builds differed in: ' . implode( ', ', $differing_files ) );

	// --destination is an override: without it the build uses the address saved in the settings, and refuses when there is none.
	$saved_address = get_option( \Staticberg\Build\BuildStore::DESTINATION_OPTION, null );
	try {
		delete_option( \Staticberg\Build\BuildStore::DESTINATION_OPTION );
		$unsaved_output = trailingslashit( sys_get_temp_dir() ) . 'staticberg-export-unsaved-' . wp_generate_password( 12, false );
		$output_dirs[]  = $unsaved_output;
		$unsaved_result = WP_CLI::runcommand(
			'staticberg build --skip-validation --output=' . escapeshellarg( $unsaved_output ),
			array(
				'return'     => 'all',
				'exit_error' => false,
			)
		);
		staticberg_source_test_assert( 0 !== $unsaved_result->return_code && str_contains( $unsaved_result->stderr, '--destination' ) && ! file_exists( $unsaved_output ), 'The WP-CLI build ran without any address: ' . $unsaved_result->stdout . $unsaved_result->stderr );
		update_option( \Staticberg\Build\BuildStore::DESTINATION_OPTION, $destination_urls[1], false );
		$saved_output  = trailingslashit( sys_get_temp_dir() ) . 'staticberg-export-saved-' . wp_generate_password( 12, false );
		$output_dirs[] = $saved_output;
		$saved_result  = WP_CLI::runcommand(
			'staticberg build --skip-validation --output=' . escapeshellarg( $saved_output ),
			array(
				'return'     => 'all',
				'exit_error' => false,
			)
		);
		$saved_info    = is_file( $saved_output . '/staticberg-manifest.json' ) ? json_decode( \Staticberg\Source\SourceFilesystem::read_file( $saved_output . '/staticberg-manifest.json' ), true ) : array();
		staticberg_source_test_assert( 0 === $saved_result->return_code && ( $saved_info['destination'] ?? '' ) === $destination_urls[1], 'The WP-CLI build did not use the saved address: ' . $saved_result->stdout . $saved_result->stderr );
	} finally {
		if ( null === $saved_address ) {
			delete_option( \Staticberg\Build\BuildStore::DESTINATION_OPTION );
		} else {
			update_option( \Staticberg\Build\BuildStore::DESTINATION_OPTION, $saved_address, false );
		}
	}

	$topic_items = ( new \Staticberg\Build\SiteSnapshot() )->take();
	$topic_item  = $topic_items[ 'staticberg_topic:' . $topic_term_id ] ?? null;
	staticberg_source_test_assert( null !== $topic_item, 'A custom taxonomy term is not part of the change list.' );
	$topic_change = \Staticberg\Build\BuildDiagnostics::describe_change( array( 'change' => 'edited' ) + $topic_item );
	staticberg_source_test_assert( 'Term updated' === $topic_change['detail'], 'A changed term was not described as one.' );

	$topic_template_id  = wp_insert_post(
		array(
			'post_type'    => 'wp_template',
			'post_name'    => 'taxonomy-staticberg_topic',
			'post_title'   => 'Staticberg topic template',
			'post_status'  => 'publish',
			'post_content' => '<!-- wp:query-pagination /-->',
		)
	);
	$fixture_post_ids[] = (int) $topic_template_id;
	wp_set_object_terms( $topic_template_id, get_stylesheet(), 'wp_theme' );
	$topic_location = ( new \Staticberg\Build\ProblemLocator(
		array(
			'topic/index.html' => array(
				'type'     => 'term',
				'id'       => $topic_term_id,
				'taxonomy' => 'staticberg_topic',
			),
		)
	) )->locate(
		array(
			'code'   => 'unsupported_independent_pagination',
			'target' => '',
			'routes' => array( 'topic/index.html' ),
		)
	);
	staticberg_source_test_assert( get_stylesheet() . '//taxonomy-staticberg_topic' === ( $topic_location['id'] ?? '' ), 'A problem on a term page did not point at its template.' );

	// The command must not report success for a site with a dead link.
	wp_update_post(
		array(
			'ID'           => $page_id,
			'post_content' => '<!-- wp:paragraph --><p><a href="' . esc_url( home_url( '/staticberg-nowhere/' ) ) . '">Nowhere</a></p><!-- /wp:paragraph -->',
		)
	);
	$broken_output = trailingslashit( sys_get_temp_dir() ) . 'staticberg-export-broken-' . wp_generate_password( 12, false );
	$output_dirs[] = $broken_output;
	$broken_result = WP_CLI::runcommand(
		'staticberg build --destination=' . escapeshellarg( $destination_urls[0] ) . ' --output=' . escapeshellarg( $broken_output ),
		array(
			'return'     => 'all',
			'exit_error' => false,
		)
	);
	staticberg_source_test_assert( 0 !== $broken_result->return_code && str_contains( $broken_result->stdout, '/staticberg-nowhere/' ) && ! str_contains( $broken_result->stdout, 'Success:' ), 'The WP-CLI build command reported success for a dead link: ' . $broken_result->stdout . $broken_result->stderr );
} finally {
	if ( is_callable( $missing_feed_filter ) ) {
		remove_filter( 'pre_http_request', $missing_feed_filter, 10 );
	}
	if ( $page_id > 0 ) {
		wp_delete_post( $page_id, true );
	}
	if ( $posts_page_id > 0 && ! is_wp_error( $posts_page_id ) ) {
		wp_delete_post( $posts_page_id, true );
	}
	if ( $fixture_post_id > 0 ) {
		wp_delete_post( $fixture_post_id, true );
	}
	foreach ( $fixture_post_ids as $fixture_id ) {
		wp_delete_post( $fixture_id, true );
	}
	foreach ( array_merge( $excluded_post_ids, $fixture_book_ids ) as $fixture_id ) {
		wp_delete_post( $fixture_id, true );
	}
	wp_delete_file( $test_post_type_plugin );
	foreach ( $fixture_term_ids as $taxonomy_name => $term_ids ) {
		foreach ( array_reverse( $term_ids ) as $term_id ) {
			wp_delete_term( $term_id, $taxonomy_name );
		}
	}
	foreach ( array( 'staticberg_topic', 'staticberg_shelf', 'staticberg_hidden' ) as $taxonomy_name ) {
		if ( taxonomy_exists( $taxonomy_name ) ) {
			unregister_taxonomy( $taxonomy_name );
		}
	}
	if ( post_type_exists( $test_post_type_name ) ) {
		unregister_post_type( $test_post_type_name );
	}
	flush_rewrite_rules( false );
	update_option( 'posts_per_page', $original_page_size );
	update_option( 'show_on_front', $original_show_on_front );
	update_option( 'page_on_front', $original_front_page_id );
	update_option( 'page_for_posts', $original_posts_page_id );
	update_option( 'permalink_structure', $original_permalink_structure );
	global $wp_rewrite;
	if ( isset( $wp_rewrite ) && $wp_rewrite instanceof WP_Rewrite ) {
		$wp_rewrite->set_permalink_structure( $original_permalink_structure );
	}
	foreach ( $output_dirs as $output_dir ) {
		\Staticberg\Source\SourceFilesystem::remove_tree( $output_dir );
	}
	foreach ( $archive_paths as $archive_path ) {
		wp_delete_file( $archive_path );
	}
	\Staticberg\Source\SourceFilesystem::remove_tree( $fixture_root );
}

WP_CLI::success( 'Multi-page export integration checks passed for root and project destinations.' );
