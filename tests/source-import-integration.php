<?php
/**
 * Exercises portable source import, idempotence, and three-way conflict detection.
 *
 * @package Staticberg\Tests
 */

use Staticberg\PortableSource\PortableIdMapper;
use Staticberg\Cli\CLI;
use Staticberg\PortableSource\PortableMediaReferences;
use Staticberg\PortableSource\PortableMediaImporter;
use Staticberg\PortableSource\PortablePatternReferences;
use Staticberg\PortableSource\PortableAuthorMapper;
use Staticberg\PortableSource\PortableSourceImporter;
use Staticberg\PortableSource\PortableSourceExporter;
use Staticberg\PortableSource\PortableSourceReader;
use Staticberg\PortableSource\PortableSourceWriter;
use Staticberg\PortableSource\PortableSourceStorage;
use Staticberg\PortableSource\PortableTermMapper;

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

/**
 * Sorts object-like array keys recursively while preserving list order for source comparisons.
 *
 * @param mixed $value Snapshot value.
 * @return mixed Canonicalized value.
 */
function staticberg_source_import_test_canonicalize( mixed $value ): mixed {
	if ( ! is_array( $value ) ) {
		return $value;
	}
	foreach ( $value as $key => $child ) {
		$value[ $key ] = staticberg_source_import_test_canonicalize( $child );
	}
	if ( array() !== $value && array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
		ksort( $value );
	}
	return $value;
}

/**
 * Removes an integration test's isolated temporary directory tree.
 *
 * @param string $path Unique test-owned temporary directory.
 */
function staticberg_source_import_test_remove_tree( string $path ): void {
	if ( ! is_dir( $path ) || is_link( $path ) ) {
		return;
	}
	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $iterator as $entry ) {
		if ( $entry->isDir() && ! $entry->isLink() ) {
			rmdir( $entry->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove directories from this test's unique temporary tree.
		} else {
			wp_delete_file( $entry->getPathname() );
		}
	}
	rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove this test's isolated temporary root.
}

require_once __DIR__ . '/helpers/source-import-relationship-rollback.php';

$source                                      = ( new PortableSourceReader() )->read( '/var/www/html/wp-content/plugins/staticberg/fixtures/source' );
$source_id                                   = wp_generate_uuid4();
$record_id                                   = wp_generate_uuid4();
$record                                      = $source['pages'][0];
$record['metadata']['id']                    = $record_id;
$record['metadata']['slug']                  = 'staticberg-import-' . strtolower( str_replace( '-', '', $record_id ) );
$record['metadata']['title']                 = 'Staticberg Import Integration';
$source['configuration']['site']['id']       = $source_id;
$source['configuration']['site']['tagline']  = 'Portable fixture tagline';
$source['configuration']['site']['settings'] = array(
	'permalinkStructure' => '/%postname%/',
	'showOnFront'        => 'page',
	'frontPageId'        => $record_id,
	'postsPerPage'       => 12,
);
$source['configuration']['theme']            = array( 'slug' => get_stylesheet() );
$synced_pattern_id                           = wp_generate_uuid4();
$unsynced_pattern_id                         = wp_generate_uuid4();
$source['patterns']                          = array(
	'formatVersion' => 1,
	'patterns'      => array(
		array(
			'id'         => $synced_pattern_id,
			'slug'       => 'staticberg-source-synced-pattern',
			'title'      => 'Staticberg Source Synced Pattern',
			'syncStatus' => 'synced',
			'content'    => '<!-- wp:paragraph --><p>Synced source pattern</p><!-- /wp:paragraph --><!-- wp:block {"ref":"staticberg-pattern://' . $unsynced_pattern_id . '"} /-->',
		),
		array(
			'id'         => $unsynced_pattern_id,
			'slug'       => 'staticberg-source-unsynced-pattern',
			'title'      => 'Staticberg Source Unsynced Pattern',
			'syncStatus' => 'unsynced',
			'content'    => '<!-- wp:paragraph --><p>Unsynced source pattern</p><!-- /wp:paragraph -->',
		),
	),
);
$navigation_id                               = wp_generate_uuid4();
$navigation_slug                             = 'staticberg-portable-menu-' . strtolower( str_replace( '-', '', $navigation_id ) );
$source['themeCustomizations']               = array(
	'globalStyles' => array(
		'version' => WP_Theme_JSON::LATEST_SCHEMA,
		'styles'  => array( 'color' => array( 'text' => '#234567' ) ),
	),
	'templates'    => array( 'staticberg-source-template' => '<!-- wp:paragraph --><p>Portable template</p><!-- /wp:paragraph -->' ),
	'parts'        => array( 'staticberg-source-part' => '<!-- wp:site-title /-->' ),
	'navigation'   => array(
		'formatVersion' => 1,
		'menus'         => array(
			array(
				'id'      => $navigation_id,
				'slug'    => $navigation_slug,
				'title'   => 'Portable menu',
				'content' => '<!-- wp:navigation-link   { "url" : "/", "id" : "staticberg-content://' . $record['metadata']['id'] . '", "label" : "Home" } /-->',
			),
		),
	),
);
$source['pages']                             = array( $record );
$media_id                                    = wp_generate_uuid4();
$source['entities']['media'][]               = array(
	'id'      => $media_id,
	'path'    => 'images/import-fixture.png',
	'altText' => 'Imported media fixture',
	'caption' => 'Portable caption',
);
$source['configuration']['site']['logoMediaId'] = $media_id;
$source['configuration']['site']['iconMediaId'] = $media_id;
$author_id                                      = wp_generate_uuid4();
$record['metadata']['authorIds']                = array( $author_id );
$record['metadata']['featuredMediaId']          = $media_id;
$record['content']                             .= "\n<!-- wp:image {\"url\":\"staticberg-media://" . $media_id . '"} /-->';
$record['content']                             .= "\n<!-- wp:block {\"ref\":\"staticberg-pattern://" . $synced_pattern_id . '"} /-->';
$source['pages']                                = array( $record );
$source['posts']                                = array();
for ( $post_index = 1; $post_index <= 13; ++$post_index ) {
	$post_record                          = $record;
	$post_record['metadata']['id']        = wp_generate_uuid4();
	$post_record['metadata']['slug']      = sprintf( 'portable-roundtrip-post-%s-%02d', strtolower( str_replace( '-', '', $source_id ) ), $post_index );
	$post_record['metadata']['title']     = sprintf( 'Portable round-trip post %02d', $post_index );
	$post_record['metadata']['date']      = sprintf( '2026-09-%02dT12:00:00Z', $post_index );
	$post_record['content']               = sprintf( '<!-- wp:paragraph --><p>Portable round-trip post %02d.</p><!-- /wp:paragraph -->', $post_index );
	$post_record['metadata']['authorIds'] = array( $author_id );
	unset( $post_record['metadata']['featuredMediaId'] );
	$source['posts'][] = $post_record;
}
$expected_managed_content_count = count( $source['posts'] ) + count( $source['pages'] );
$importer                       = new PortableSourceImporter();
$imported_media_id              = 0;
$local_media_path               = '';
$original_attachment_bytes      = '';
$imported_page_id               = 0;
$new_page_id                    = 0;
$excluded_page_id               = 0;
$imported_parent_page_id        = 0;
$local_only_parent_id           = 0;
$adopted_pattern_post_ids       = array();
$default_hello_world            = get_page_by_path( 'hello-world', OBJECT, 'post' );
$default_hello_world_status     = $default_hello_world instanceof WP_Post ? $default_hello_world->post_status : null;
$new_media_id                   = 0;
$pattern_only_media_id          = 0;
$temporary_root                 = trailingslashit( sys_get_temp_dir() ) . 'staticberg-source-import-' . wp_generate_uuid4();
define( 'STATICBERG_PRIVATE_DIR', $temporary_root . '/private' );
$site_option_names                        = array(
	'blogname',
	'WPLANG',
	'timezone_string',
	'blogdescription',
	'permalink_structure',
	'show_on_front',
	'page_on_front',
	'page_for_posts',
	'posts_per_page',
	'site_logo',
	'site_icon',
);
$original_identity_assets_baseline_exists = false !== get_option( 'staticberg_source_identity_assets_baseline', false );
$original_identity_assets_baseline        = get_option( 'staticberg_source_identity_assets_baseline', null );
$original_custom_logo                     = get_theme_mod( 'custom_logo', 0 );
$test_author_user_id                      = wp_insert_user(
	array(
		'user_login' => 'staticberg-author-' . strtolower( str_replace( '-', '', wp_generate_uuid4() ) ),
		'user_pass'  => wp_generate_password(),
		'user_email' => 'staticberg-author-' . strtolower( str_replace( '-', '', wp_generate_uuid4() ) ) . '@example.test',
		'role'       => 'author',
	)
);

$original_site_options = array();
foreach ( $site_option_names as $option_name ) {
	$original_site_options[ $option_name ] = array(
		'exists' => null !== get_option( $option_name, null ),
		'value'  => get_option( $option_name ),
	);
}
$original_global_styles          = WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme(), false, array( 'publish', 'draft', 'private' ) );
$original_global_post_id         = (int) ( $original_global_styles['ID'] ?? 0 );
$original_global_post            = get_post( $original_global_post_id );
$original_global_baseline_exists = 0 < $original_global_post_id && metadata_exists( 'post', $original_global_post_id, '_staticberg_source_global_styles_baseline' );
$original_global_baseline        = 0 < $original_global_post_id ? get_post_meta( $original_global_post_id, '_staticberg_source_global_styles_baseline', true ) : null;
wp_mkdir_p( $temporary_root );
$media_source_root = $temporary_root . '/media-source';
wp_mkdir_p( $media_source_root . '/public/images' );
$media_bytes = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode a literal one-pixel PNG fixture for attachment integration coverage.
file_put_contents( $media_source_root . '/public/images/import-fixture.png', $media_bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create a test-owned local image fixture.

try {
	// Remove only exact namespaced fixtures left by an interrupted prior run.
	foreach ( array( 'staticberg-source-synced-pattern', 'staticberg-source-unsynced-pattern', 'staticberg-synced-pattern', 'staticberg-unsynced-pattern' ) as $fixture_slug ) {
		$stale_patterns = get_posts(
			array(
				'post_type'      => 'wp_block',
				'post_status'    => 'any',
				'name'           => $fixture_slug,
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);
		foreach ( $stale_patterns as $stale_pattern_id ) {
			wp_delete_post( (int) $stale_pattern_id, true );
		}
	}
	$fixture_posts = get_posts(
		array(
			'post_type'      => array( 'post', 'page' ),
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
		)
	);
	foreach ( $fixture_posts as $fixture_post_id ) {
		$fixture_post = get_post( $fixture_post_id );
		if ( $fixture_post instanceof WP_Post && preg_match( '/^(staticberg-import-|staticberg-parent-|staticberg-explicit-remove-|staticberg-new-|portable-roundtrip-post-)/', $fixture_post->post_name ) ) {
			wp_delete_post( $fixture_post->ID, true );
		}
	}
	$stale_category = get_term_by( 'slug', 'staticberg-test-featured', 'wp_pattern_category' );
	if ( $stale_category instanceof WP_Term ) {
		wp_delete_term( (int) $stale_category->term_id, 'wp_pattern_category' );
	}
	$url_reference_sync     = new \Staticberg\PortableSource\PortableSiteUrlReferences();
	$custom_home_url_filter = static function ( string $url ): string {
		$parts = wp_parse_url( $url );
		return 'https://www.example.test/subsite' . ( $parts['path'] ?? '/' );
	};
	add_filter( 'home_url', $custom_home_url_filter );
	try {
		$subdirectory_urls = $url_reference_sync->to_portable( 'https://example.test/subsite/page/ //example.test/subsite/asset.png https://example.test/subsite-news/page/' );
		staticberg_source_import_test_assert( '/page/ /asset.png https://example.test/subsite-news/page/' === $subdirectory_urls, 'Subdirectory home stripping mishandled www aliases, protocol-relative URLs, or a similarly prefixed unrelated path.' );
	} finally {
		remove_filter( 'home_url', $custom_home_url_filter );
	}
	// A stock wp-env Hello World post is outside the imported source and breaks reconstructed permalink checks.
	if ( $default_hello_world instanceof WP_Post ) {
		wp_update_post(
			array(
				'ID'          => $default_hello_world->ID,
				'post_status' => 'draft',
			)
		);
	}
	( new PortableAuthorMapper() )->assign( $author_id, $test_author_user_id );
	$pattern_document = array(
		'formatVersion' => 1,
		'patterns'      => array(
			array(
				'id'          => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa1',
				'slug'        => 'staticberg-synced-pattern',
				'title'       => 'Staticberg Synced Pattern',
				'description' => 'A reusable feature banner.',
				'syncStatus'  => 'synced',
				'content'     => '<!-- wp:paragraph --><p>Synced pattern content</p><!-- /wp:paragraph -->',
			),
			array(
				'id'         => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbb2',
				'slug'       => 'staticberg-unsynced-pattern',
				'title'      => 'Staticberg Unsynced Pattern',
				'syncStatus' => 'unsynced',
				'content'    => '<!-- wp:paragraph --><p>Unsynced reusable pattern content</p><!-- /wp:paragraph -->',
				'categories' => array(
					array(
						'slug' => 'staticberg-test-featured',
						'name' => 'Staticberg Test Featured',
					),
				),
			),
		),
	);
	$patterns_sync    = new \Staticberg\PortableSource\PortablePatternsSync();
	$patterns_plan    = $patterns_sync->prepare( $pattern_document );
	$patterns_state   = $patterns_sync->capture( $patterns_plan );
	$patterns_sync->apply( $patterns_plan, $patterns_state );
	$pattern_posts = array();
	foreach ( $patterns_state['post_ids'] as $portable_pattern_id => $pattern_post_id ) {
		$pattern_posts[ $portable_pattern_id ] = get_post( $pattern_post_id );
	}
	$synced_status = get_post_meta( $patterns_state['post_ids']['aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa1'], 'wp_pattern_sync_status', true );
	if ( '' === $synced_status ) {
		$synced_status = 'synced';
	}
	$unsynced_status = get_post_meta( $patterns_state['post_ids']['bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbb2'], 'wp_pattern_sync_status', true );
	staticberg_source_import_test_assert( 2 === count( $pattern_posts ) && 'synced' === $synced_status && 'unsynced' === $unsynced_status, 'Synced and unsynced portable patterns were not imported with their synchronization modes.' );
	$pattern_reference_markup = '<!-- wp:block {"ref":"staticberg-pattern://aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa1"} /-->';
	$wordpress_pattern_markup = ( new \Staticberg\PortableSource\PortablePatternReferences() )->to_wordpress( $pattern_reference_markup, $patterns_state['post_ids'] );
	$parsed_pattern_reference = parse_blocks( $wordpress_pattern_markup );
	staticberg_source_import_test_assert( $parsed_pattern_reference[0]['attrs']['ref'] === $patterns_state['post_ids']['aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa1'], 'A synced pattern reference was not mapped to the target WordPress database ID.' );
	staticberg_source_import_test_assert( ( new \Staticberg\PortableSource\PortablePatternReferences() )->to_portable( $wordpress_pattern_markup ) === $pattern_reference_markup, 'A synced pattern reference did not round-trip back to its stable UUID.' );
	$pattern_export_snapshot = array( 'patterns' => ( new \Staticberg\PortableSource\PortablePatternDocument() )->validate( $pattern_document ) );
	$patterns_sync->merge_export( $pattern_export_snapshot );
	$expected_patterns = ( new \Staticberg\PortableSource\PortablePatternDocument() )->validate( $pattern_document );
	staticberg_source_import_test_assert( $expected_patterns === $pattern_export_snapshot['patterns'], 'Pattern import/export did not preserve the portable pattern library.' );
	staticberg_source_import_test_assert( 'Staticberg Test Featured' === $pattern_export_snapshot['patterns']['patterns'][1]['categories'][0]['name'], 'Pattern category names and slugs were not preserved through export.' );
	staticberg_source_import_test_assert( 'A reusable feature banner.' === $pattern_export_snapshot['patterns']['patterns'][0]['description'], 'Pattern descriptions were not preserved through export.' );
	staticberg_source_import_test_assert( $patterns_sync->rollback( $patterns_state ), 'Portable pattern import state could not be rolled back.' );
	staticberg_source_import_test_assert( false === get_term_by( 'slug', 'staticberg-test-featured', 'wp_pattern_category' ), 'Rollback left behind a pattern category created by the test import.' );
	$font_directory = wp_font_dir();
	$font_relative  = 'staticberg-font-' . strtolower( str_replace( '-', '', wp_generate_uuid4() ) ) . '.woff2';
	$font_file      = trailingslashit( $font_directory['basedir'] ) . $font_relative;
	wp_mkdir_p( dirname( $font_file ) );
	file_put_contents( $font_file, 'portable local font fixture' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create a synthetic local font asset for round-trip coverage.
	$font_styles    = array(
		'settings' => array(
			'typography' => array(
				'fontFamilies' => array(
					'custom' => array(
						array(
							'name'       => 'Portable Fixture Font',
							'fontFamily' => 'Portable Fixture Font',
							'fontFace'   => array( array( 'src' => array( trailingslashit( $font_directory['url'] ) . $font_relative ) ) ),
						),
					),
				),
			),
		),
	);
	$font_source    = array( 'themeCustomizations' => array( 'globalStyles' => $font_styles ) );
	$font_overrides = ( new \Staticberg\PortableSource\PortableDesignAssetsSync() )->merge_export( $font_source );
	$font_token     = 'staticberg-public://fonts/' . $font_relative;
	staticberg_source_import_test_assert( $font_token === $font_source['themeCustomizations']['globalStyles']['settings']['typography']['fontFamilies']['custom'][0]['fontFace'][0]['src'][0], 'A local Font Library URL was not normalized to a portable token.' );
	staticberg_source_import_test_assert( isset( $font_overrides[ 'design/fonts/' . $font_relative ] ), 'A referenced local font was not selected for portable export.' );
	$font_source_root = $temporary_root . '/font-roundtrip';
	wp_mkdir_p( $font_source_root . '/public/design/fonts' );
	copy( $font_file, $font_source_root . '/public/design/fonts/' . $font_relative ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- Copy a test-owned local font into the isolated portable source fixture.
	wp_delete_file( $font_file );
	$font_import_plan = ( new \Staticberg\PortableSource\PortableDesignAssetsSync() )->prepare_import( $font_source['themeCustomizations'], $font_source_root );
	staticberg_source_import_test_assert( str_starts_with( $font_import_plan['customizations']['globalStyles']['settings']['typography']['fontFamilies']['custom'][0]['fontFace'][0]['src'][0], trailingslashit( $font_directory['url'] ) ), 'A portable font token was not rewritten for the target WordPress font directory.' );
	$font_imported_files = array();
	( new \Staticberg\PortableSource\PortableDesignAssetsSync() )->apply_import( $font_import_plan, $font_imported_files );
	staticberg_source_import_test_assert( is_file( $font_file ) && 'portable local font fixture' === file_get_contents( $font_file ), 'A portable font was not restored into the target WordPress font directory.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a test-owned local font fixture.
	staticberg_source_import_test_assert( ( new \Staticberg\PortableSource\PortableDesignAssetsSync() )->rollback( $font_imported_files ) && ! file_exists( $font_file ), 'Portable font files were not removed during import rollback.' );
	$resolved_lock = ( new \Staticberg\PortableSource\PortableDependencyResolver() )->resolve( $source['configuration'], 'wp-env-test' );
	staticberg_source_import_test_assert( 'wp-env-test' === $resolved_lock['buildEnvironment'] && get_stylesheet() === $resolved_lock['theme']['slug'], 'Exact dependency lock resolution did not capture the active runtime.' );
	$github_configuration          = $source['configuration'];
	$github_configuration['theme'] = array(
		'repository'   => 'https://github.com/staticberg/example-theme.git',
		'ref'          => 'main',
		'subdirectory' => 'theme',
	);
	$github_commit                 = str_repeat( 'a', 40 );
	$github_api_mock               = static function ( $preempt, $arguments, $url ) use ( $github_commit ) {
		if ( str_contains( $url, 'api.github.com/repos/staticberg/example-theme/commits/main' ) ) {
			return array(
				'headers'  => array(),
				'body'     => wp_json_encode( array( 'sha' => $github_commit ) ),
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		}
		return $preempt;
	};
	add_filter( 'pre_http_request', $github_api_mock, 10, 3 );
	try {
		$github_lock = ( new \Staticberg\PortableSource\PortableDependencyResolver() )->resolve( $github_configuration, 'wp-env-test' );
	} finally {
		remove_filter( 'pre_http_request', $github_api_mock, 10 );
	}
	staticberg_source_import_test_assert( $github_commit === $github_lock['theme']['commit'], 'GitHub branch resolution did not lock the full immutable commit SHA.' );
	$github_install_requires_full_sha = false;
	try {
		$incomplete_github_lock                    = $github_lock;
		$incomplete_github_lock['theme']['commit'] = substr( $github_commit, 0, 12 );
		( new \Staticberg\PortableSource\PortableDependencyInstaller() )->install_missing( $github_configuration, $incomplete_github_lock, 'wp-env-test' );
	} catch ( InvalidArgumentException $exception ) {
		$github_install_requires_full_sha = str_contains( $exception->getMessage(), 'full locked commit SHA' );
	}
	staticberg_source_import_test_assert( $github_install_requires_full_sha, 'GitHub theme installation accepted an abbreviated rather than full commit SHA.' );
	$rollback_plugin_slug = 'staticberg-rollback-probe';
	$rollback_plugin_dir  = WP_PLUGIN_DIR . '/' . $rollback_plugin_slug;
	$plugin_archive_path  = wp_tempnam( 'staticberg-plugin-package-' );
	$theme_archive_path   = wp_tempnam( 'staticberg-theme-package-' );
	$plugin_zip           = new ZipArchive();
	$theme_zip            = new ZipArchive();
	staticberg_source_import_test_assert( true === $plugin_zip->open( $plugin_archive_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'The rollback plugin archive could not be created.' );
	$plugin_zip->addFromString( $rollback_plugin_slug . '/' . $rollback_plugin_slug . '.php', "<?php\n/*\nPlugin Name: Staticberg rollback probe\nVersion: 1.0.0\n*/\n" );
	$plugin_zip->close();
	staticberg_source_import_test_assert( true === $theme_zip->open( $theme_archive_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'The rollback theme archive could not be created.' );
	$theme_zip->addFromString( 'github-root/theme/style.css', "/*\nTheme Name: Rollback Probe\nVersion: 0.0.1\n*/\n" );
	$theme_zip->close();
	$plugin_archive_bytes       = file_get_contents( $plugin_archive_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a locally generated ZIP fixture for the HTTP mock.
	$theme_archive_bytes        = file_get_contents( $theme_archive_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a locally generated ZIP fixture for the HTTP mock.
	$rollback_lock              = $github_lock;
	$rollback_lock['theme']     = array(
		'slug'    => 'staticberg-rollback-theme',
		'version' => '9.9.9',
		'commit'  => $github_commit,
	);
	$rollback_lock['plugins'][] = array(
		'slug'    => $rollback_plugin_slug,
		'version' => '1.0.0',
	);
	$rollback_http_mock         = static function ( $preempt, $arguments, $url ) use ( $plugin_archive_bytes, $theme_archive_bytes, $github_commit, $rollback_plugin_slug ) {
		$body = null;
		if ( str_contains( $url, 'downloads.wordpress.org/plugin/' . $rollback_plugin_slug . '.1.0.0.zip' ) ) {
			$body = $plugin_archive_bytes;
		} elseif ( str_contains( $url, 'api.github.com/repos/staticberg/example-theme/zipball/' . $github_commit ) ) {
			$body = $theme_archive_bytes;
		}
		if ( null === $body ) {
			return $preempt;
		}
		if ( ! empty( $arguments['stream'] ) && ! empty( $arguments['filename'] ) ) {
			file_put_contents( $arguments['filename'], $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Populate a temporary download file for a pre_http_request test mock.
			$body = '';
		}
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	};
	add_filter( 'pre_http_request', $rollback_http_mock, 10, 3 );
	$dependency_rollback_observed = false;
	try {
		( new \Staticberg\PortableSource\PortableDependencyInstaller() )->install_missing( $github_configuration, $rollback_lock, 'wp-env-test' );
	} catch ( RuntimeException $exception ) {
		$dependency_rollback_observed = str_contains( $exception->getMessage(), 'style.css version' ) && ! file_exists( $rollback_plugin_dir );
	} finally {
		remove_filter( 'pre_http_request', $rollback_http_mock, 10 );
		wp_delete_file( $plugin_archive_path );
		wp_delete_file( $theme_archive_path );
		if ( file_exists( $rollback_plugin_dir ) ) {
			WP_Filesystem();
			global $wp_filesystem;
			$wp_filesystem->delete( $rollback_plugin_dir, true );
		}
	}
	staticberg_source_import_test_assert( $dependency_rollback_observed, 'A failed later GitHub theme install did not roll back the plugin installed earlier in the same operation.' );
	$unsupported_git_rejected = false;
	try {
		( new \Staticberg\PortableSource\PortableDependencyResolver() )->resolve(
			array_replace(
				$github_configuration,
				array(
					'theme' => array(
						'repository' => 'https://gitlab.com/acme/theme.git',
						'ref'        => 'main',
					),
				)
			),
			'wp-env-test'
		);
	} catch ( InvalidArgumentException $exception ) {
		$unsupported_git_rejected = str_contains( $exception->getMessage(), 'GitHub' );
	}
	staticberg_source_import_test_assert( $unsupported_git_rejected, 'Git dependency resolution accepted an unsupported host.' );
	$dependency_mismatch_rejected = false;
	try {
		( new \Staticberg\PortableSource\PortableDependencyInstaller() )->install_missing( $source['configuration'], $resolved_lock, 'different-build' );
	} catch ( InvalidArgumentException $exception ) {
		$dependency_mismatch_rejected = str_contains( $exception->getMessage(), 'does not match the exact dependency lock' );
	}
	staticberg_source_import_test_assert( $dependency_mismatch_rejected, 'Dependency installation did not reject a mismatched build environment before package writes.' );
	$already_installed = ( new \Staticberg\PortableSource\PortableDependencyInstaller() )->install_missing( $source['configuration'], $resolved_lock, 'wp-env-test' );
	staticberg_source_import_test_assert( array() === $already_installed, 'The explicit dependency installer reported already-matching packages as newly installed.' );
	$unsupported_customization_source                        = $source;
	$unsupported_customization_source['themeCustomizations'] = array(
		'navigation' => array(
			'formatVersion' => 1,
			'menus'         => array( array( 'unsupported' => true ) ),
		),
	);
	$customization_rejected                                  = false;
	try {
		$importer->import( $unsupported_customization_source, $media_source_root );
	} catch ( InvalidArgumentException $exception ) {
		$customization_rejected = str_contains( $exception->getMessage(), 'Each portable navigation menu' );
	}
	staticberg_source_import_test_assert( $customization_rejected, 'Unsupported portable theme customizations were silently ignored during import.' );
	staticberg_source_import_test_assert( '' === get_option( 'staticberg_source_identity', '' ), 'A rejected theme customization import linked the workspace before preflight completed.' );
	$missing_theme_source                           = $source;
	$missing_theme_source['configuration']['theme'] = array( 'slug' => 'staticberg-not-installed-fixture' );
	$missing_theme_rejected                         = false;
	$missing_theme_message                          = '';
	try {
		$importer->import( $missing_theme_source, $media_source_root );
	} catch ( InvalidArgumentException $exception ) {
		$missing_theme_message  = $exception->getMessage();
		$missing_theme_rejected = str_contains( $exception->getMessage(), 'theme that is not active' );
	}
	staticberg_source_import_test_assert( $missing_theme_rejected, 'A customization for an inactive theme was not rejected: ' . $missing_theme_message );
	staticberg_source_import_test_assert( ! wp_get_theme( 'staticberg-not-installed-fixture' )->exists(), 'Import unexpectedly installed the theme declared by portable source.' );
	$first = $importer->import( $source, $media_source_root );
	staticberg_source_import_test_assert( $expected_managed_content_count === $first['created'], 'The first source import did not create every portable post and page.' );
	staticberg_source_import_test_assert( $GLOBALS['wp_rewrite']->permalink_structure === $source['configuration']['site']['settings']['permalinkStructure'], 'Importing portable permalink settings did not update the active rewrite structure.' );
	$imported_page_id = ( new PortableIdMapper() )->find_post_id( $record_id );
	staticberg_source_import_test_assert( 0 !== $imported_page_id, 'The imported page was not mapped to its portable ID.' );
	$cli_source_directory = $temporary_root . '/cli-source';
	( new PortableSourceWriter() )->write( $cli_source_directory, $source, null, $media_source_root . '/public' );
	$storage = new PortableSourceStorage();
	$storage->store( $cli_source_directory );
	$cli = CLI::get_instance();
	$cli->import_source( array(), array() );
	$cli_export_path = $temporary_root . '/cli-default-export';
	$cli->export_source( array(), array( 'output' => $cli_export_path ) );
	$cli_export = ( new PortableSourceReader() )->read( $cli_export_path );
	staticberg_source_import_test_assert( $cli_export['configuration']['site']['id'] === $source['configuration']['site']['id'], 'CLI import/export did not use the retained snapshot by default.' );
	$adoption_target_id = wp_insert_post(
		array(
			'post_type'   => 'wp_block',
			'post_status' => 'draft',
			'post_title'  => 'Adoption target pattern',
			'post_name'   => 'staticberg-adoption-target-' . strtolower( str_replace( '-', '', wp_generate_uuid4() ) ),
		),
		true
	);
	$adoption_source_id = wp_insert_post(
		array(
			'post_type'    => 'wp_block',
			'post_status'  => 'draft',
			'post_title'   => 'Adoption source pattern',
			'post_name'    => 'staticberg-adoption-source-' . strtolower( str_replace( '-', '', wp_generate_uuid4() ) ),
			'post_content' => '<!-- wp:block {"ref":' . (int) $adoption_target_id . '} /-->',
		),
		true
	);
	staticberg_source_import_test_assert( is_int( $adoption_target_id ) && is_int( $adoption_source_id ), 'The unlinked pattern adoption fixtures could not be created.' );
	$adopted_pattern_post_ids = array( $adoption_source_id, $adoption_target_id );
	foreach ( $adopted_pattern_post_ids as $adoption_post_id ) {
		wp_update_post(
			array(
				'ID'          => $adoption_post_id,
				'post_status' => 'publish',
			)
		);
		delete_post_meta( $adoption_post_id, '_staticberg_source_pattern_id' ); // Simulate patterns created before the workspace was linked.
	}
	$incomplete_adoption_rejected = false;
	try {
		( new \Staticberg\PortableSource\PortablePatternsSync() )->adopt_patterns( array( $adoption_source_id ) );
	} catch ( InvalidArgumentException $exception ) {
		$incomplete_adoption_rejected = str_contains( $exception->getMessage(), 'must also be selected for adoption' );
	}
	staticberg_source_import_test_assert( $incomplete_adoption_rejected && '' === get_post_meta( $adoption_source_id, '_staticberg_source_pattern_id', true ), 'Adoption assigned a pattern UUID before validating the complete reference group.' );
	$adopted_pattern_mapping  = ( new \Staticberg\PortableSource\PortablePatternsSync() )->adopt_patterns( $adopted_pattern_post_ids );
	$adopted_pattern_snapshot = array( 'patterns' => $source['patterns'] );
	( new \Staticberg\PortableSource\PortablePatternsSync() )->merge_export( $adopted_pattern_snapshot );
	staticberg_source_import_test_assert( 2 === count( $adopted_pattern_mapping ) && 4 === count( $adopted_pattern_snapshot['patterns']['patterns'] ?? array() ), 'Explicitly adopted patterns were not assigned portable IDs and exported.' );
	$adoption_source_portable_id = get_post_meta( $adoption_source_id, '_staticberg_source_pattern_id', true );
	$adopted_source_pattern      = array_values( array_filter( $adopted_pattern_snapshot['patterns']['patterns'], static fn( array $pattern ): bool => $adoption_source_portable_id === $pattern['id'] ) );
	staticberg_source_import_test_assert( 1 === count( $adopted_source_pattern ) && str_contains( $adopted_source_pattern[0]['content'], 'staticberg-pattern://' . get_post_meta( $adoption_target_id, '_staticberg_source_pattern_id', true ) ), 'Adopting a referenced pattern group did not rewrite the nested local database ID to a portable UUID.' );
	foreach ( $adopted_pattern_post_ids as $adoption_post_id ) {
		wp_delete_post( $adoption_post_id, true );
	}
	$adopted_pattern_post_ids = array();
	$media_matches            = get_posts(
		array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'meta_key'       => '_staticberg_source_media_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Verify the portable media mapping created by this integration test.
			'meta_value'     => $media_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Verify the portable media mapping created by this integration test.
		)
	);
	$imported_media_id        = (int) ( $media_matches[0] ?? 0 );
	staticberg_source_import_test_assert( 0 < $imported_media_id, 'The portable media entity was not imported as a mapped attachment.' );
	staticberg_source_import_test_assert( str_contains( get_post( $imported_page_id )->post_content, (string) wp_get_attachment_url( $imported_media_id ) ), 'A portable inline media token was not rewritten to the local attachment URL.' );
	$local_media_path          = (string) get_attached_file( $imported_media_id );
	$original_attachment_bytes = (string) file_get_contents( $local_media_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a test-owned attachment for restoration after export coverage.
	staticberg_source_import_test_assert( 'Imported media fixture' === get_post_meta( $imported_media_id, '_wp_attachment_image_alt', true ), 'Portable alt text was not applied to the attachment.' );
	staticberg_source_import_test_assert( get_post( $imported_media_id )->post_excerpt === 'Portable caption', 'Portable caption was not applied to the attachment.' );
	staticberg_source_import_test_assert( (int) get_post_thumbnail_id( $imported_page_id ) === $imported_media_id, 'Portable featured media was not assigned to the imported page.' );
	staticberg_source_import_test_assert( (int) get_post( $imported_page_id )->post_author === $test_author_user_id, 'Portable author UUID was not resolved to its explicitly mapped WordPress user.' );
	staticberg_source_import_test_assert( (int) get_option( 'site_logo' ) === $imported_media_id && (int) get_option( 'site_icon' ) === $imported_media_id, 'Portable site logo and icon media references were not applied.' );
	$imported_term_ids = ( new PortableTermMapper() )->portable_ids_for_post( $imported_page_id );
	staticberg_source_import_test_assert(
		$imported_term_ids === $record['metadata']['termIds'],
		'The imported page did not retain its portable category/tag assignments.'
	);
	staticberg_source_import_test_assert( 'Staticberg portable fixture' === get_option( 'blogname' ), 'The imported portable site title was not applied.' );
	staticberg_source_import_test_assert( 'en_US' === get_locale(), 'The imported portable language was not normalized to WordPress locale format.' );
	$portable_default_language                               = $source['configuration']['site']['language'];
	$non_english_source                                      = $source;
	$non_english_source['configuration']['site']['language'] = 'fr-FR';
	if ( in_array( 'fr_FR', get_available_languages(), true ) ) {
		$importer->import( $non_english_source, $media_source_root );
		staticberg_source_import_test_assert( 'fr_FR' === get_option( 'WPLANG' ) && 'fr_FR' === get_locale(), 'A non-English source language was not applied to both the option and active locale.' );
		$importer->import( $source, $media_source_root );
		staticberg_source_import_test_assert( hash_equals( $portable_default_language, str_replace( '_', '-', get_option( 'WPLANG' ) ) ), 'Re-importing the original locale did not converge after a non-English source update.' );
	}
	staticberg_source_import_test_assert( 'UTC' === get_option( 'timezone_string' ), 'The imported portable timezone was not applied.' );
	staticberg_source_import_test_assert( 'Portable fixture tagline' === get_option( 'blogdescription' ), 'The imported portable tagline was not applied.' );
	staticberg_source_import_test_assert( '/%postname%/' === get_option( 'permalink_structure' ), 'The imported permalink structure was not applied.' );
	staticberg_source_import_test_assert( 'page' === get_option( 'show_on_front' ), 'The imported front-page mode was not applied.' );
	staticberg_source_import_test_assert( (int) get_option( 'page_on_front' ) === $imported_page_id, 'The portable front-page UUID was not resolved to its imported page.' );
	staticberg_source_import_test_assert( 12 === (int) get_option( 'posts_per_page' ), 'The imported pagination setting was not applied.' );
	$imported_global_styles = WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme(), false, array( 'publish', 'draft', 'private' ) );
	$imported_global_config = json_decode( $imported_global_styles['post_content'] ?? '', true );
	staticberg_source_import_test_assert( '#234567' === ( $imported_global_config['styles']['color']['text'] ?? '' ), 'Portable global styles were not applied to the active theme.' );
	$navigation_posts = get_posts(
		array(
			'post_type'      => 'wp_navigation',
			'post_status'    => array( 'publish', 'draft', 'private' ),
			'posts_per_page' => 2,
			'meta_key'       => '_staticberg_source_navigation_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Resolve the test menu by its stable portable ID.
			'meta_value'     => $navigation_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Resolve the test menu by its stable portable ID.
		)
	);
	staticberg_source_import_test_assert( 1 === count( $navigation_posts ) && str_contains( $navigation_posts[0]->post_content, '"id":' . $imported_page_id ), 'Portable navigation menu content or page-ID mapping was not imported.' );
	$navigation_post_id = $navigation_posts[0]->ID;
	$imported_template  = get_block_template( get_stylesheet() . '//staticberg-source-template', 'wp_template' );
	staticberg_source_import_test_assert( $imported_template instanceof WP_Block_Template && str_contains( $imported_template->content, 'Portable template' ), 'Portable block template markup was not applied to WordPress.' );
	$template_post_id = (int) $imported_template->wp_id;
	wp_update_post(
		array(
			'ID'           => $template_post_id,
			'post_content' => '<!-- wp:paragraph --><p>Local template edit</p><!-- /wp:paragraph -->',
		)
	);
	$conflicting_template_source = $source;
	$conflicting_template_source['themeCustomizations']['templates']['staticberg-source-template'] = '<!-- wp:paragraph --><p>Source template edit</p><!-- /wp:paragraph -->';
	$template_conflict_detected = false;
	try {
		$importer->import( $conflicting_template_source, $media_source_root );
	} catch ( InvalidArgumentException $exception ) {
		$template_conflict_detected = str_contains( $exception->getMessage(), 'block templates have conflicting' );
	}
	staticberg_source_import_test_assert( $template_conflict_detected, 'Divergent source and workspace block-template edits were not rejected.' );
	staticberg_source_import_test_assert( str_contains( get_post( $template_post_id )->post_content, 'Local template edit' ), 'Rejecting a template conflict overwrote the local template.' );
	wp_update_post(
		array(
			'ID'           => $template_post_id,
			'post_content' => $imported_template->content,
		)
	);
	$imported_part = get_block_template( get_stylesheet() . '//staticberg-source-part', 'wp_template_part' );
	staticberg_source_import_test_assert( $imported_part instanceof WP_Block_Template && str_contains( $imported_part->content, 'wp:site-title' ), 'Portable template-part markup was not applied to WordPress.' );
	$global_style_post_id                          = (int) $imported_global_styles['ID'];
	$original_imported_style_content               = get_post( $global_style_post_id )->post_content;
	$local_style_config                            = $imported_global_config;
	$local_style_config['styles']['color']['text'] = '#112233';
	wp_update_post(
		array(
			'ID'           => $global_style_post_id,
			'post_content' => wp_json_encode( $local_style_config ),
		)
	);
	$conflicting_style_source = $source;
	$conflicting_style_source['themeCustomizations']['globalStyles']['styles']['color']['text'] = '#445566';
	$style_conflict_detected = false;
	try {
		$importer->import( $conflicting_style_source, $media_source_root );
	} catch ( InvalidArgumentException $exception ) {
		$style_conflict_detected = str_contains( $exception->getMessage(), 'global styles have conflicting' );
	}
	staticberg_source_import_test_assert( $style_conflict_detected, 'Divergent source and workspace global-style edits were not rejected.' );
	$preserved_style_config = json_decode( get_post( $global_style_post_id )->post_content, true );
	staticberg_source_import_test_assert( '#112233' === ( $preserved_style_config['styles']['color']['text'] ?? '' ), 'Rejecting a global-style conflict overwrote the local edit.' );
	wp_update_post(
		array(
			'ID'           => $global_style_post_id,
			'post_content' => $original_imported_style_content,
		)
	);
	$source['configuration']['site']['title'] = 'Incoming title update';
	$settings_update                          = $importer->import( $source, $media_source_root );
	staticberg_source_import_test_assert( $expected_managed_content_count === $settings_update['unchanged'], 'A settings-only source update unexpectedly changed content.' );
	staticberg_source_import_test_assert( 'Incoming title update' === get_option( 'blogname' ), 'An incoming-only site title update was not applied.' );

	$second = $importer->import( $source, $media_source_root );
	staticberg_source_import_test_assert( $expected_managed_content_count === $second['unchanged'], 'Importing an unchanged source was not idempotent.' );
	$reimported_media_ids = get_posts(
		array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_key'       => '_staticberg_source_media_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Verify repeated imports retain a single stable media mapping.
			'meta_value'     => $media_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Verify repeated imports retain a single stable media mapping.
		)
	);
	staticberg_source_import_test_assert( array( $imported_media_id ) === array_map( 'intval', $reimported_media_ids ), 'Repeated source imports duplicated the portable media attachment.' );
	update_option( 'blogname', 'Workspace title edit' );
	$GLOBALS['wp_rewrite']->set_permalink_structure( '/%category%/%postname%/' );
	$local_settings = $importer->import( $source, $media_source_root );
	staticberg_source_import_test_assert( $expected_managed_content_count === $local_settings['unchanged'], 'A local-only site setting edit unexpectedly changed content.' );
	$conflicting_settings                                   = $source;
	$conflicting_settings['configuration']['site']['title'] = 'Conflicting source title';
	$settings_conflict_detected                             = false;
	try {
		$importer->import( $conflicting_settings, $media_source_root );
	} catch ( InvalidArgumentException $exception ) {
		$settings_conflict_detected = str_contains( $exception->getMessage(), 'site settings have conflicting' );
	}
	staticberg_source_import_test_assert( $settings_conflict_detected, 'Divergent local and incoming site setting edits were not rejected.' );

	$source['pages'][0]['metadata']['title'] = 'Updated by portable source';
	$updated                                 = $importer->import( $source, $media_source_root );
	staticberg_source_import_test_assert( 1 === $updated['updated'], 'An incoming-only change did not update the managed page.' );
	staticberg_source_import_test_assert( 'Updated by portable source' === get_post( $imported_page_id )->post_title, 'The incoming title was not applied.' );
	$source['entities']['categories'][0]['name'] = 'Guides from source';
	$taxonomy_update                             = $importer->import( $source, $media_source_root );
	staticberg_source_import_test_assert( $expected_managed_content_count === $taxonomy_update['unchanged'], 'A taxonomy-only source update unexpectedly changed content.' );
	$category_mapping = ( new PortableTermMapper() )->find( $source['entities']['categories'][0]['id'] );
	staticberg_source_import_test_assert(
		null !== $category_mapping && 'Guides from source' === get_term( $category_mapping['term_id'] )->name,
		'The incoming category edit was not applied to WordPress.'
	);
	$media_path          = $media_source_root . '/public/images/import-fixture.png';
	$updated_media_bytes = 'Updated portable media bytes.';
	file_put_contents( $media_path, $updated_media_bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Simulate a source-side media update in this isolated fixture.
	$media_source_checkout = $temporary_root . '/media-source-checkout';
	( new PortableSourceWriter() )->write( $media_source_checkout, $source, null, $media_source_root . '/public' );
	$media_export_path = $temporary_root . '/media-export-before-import';
	( new PortableSourceExporter() )->export( $media_source_checkout, $media_export_path );
	staticberg_source_import_test_assert(
		hash_equals( $updated_media_bytes, file_get_contents( $media_export_path . '/public/images/import-fixture.png' ) ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read fixture output to verify source-side edits win when local bytes match their baseline.
		'A source-side media update was overwritten during export when the attachment was referenced.'
	);
	$updated_media = $importer->import( $source, $media_source_root );
	staticberg_source_import_test_assert( $expected_managed_content_count === $updated_media['unchanged'], 'A media-only source update unexpectedly changed content records.' );
	staticberg_source_import_test_assert( hash_equals( $updated_media_bytes, file_get_contents( get_attached_file( $imported_media_id ) ) ), 'A source-side media update was not applied to the mapped attachment.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read bytes from the known local fixture attachment to verify source-update behavior.
	$source['entities']['media'][0]['altText'] = 'Updated portable alt text';
	$importer->import( $source, $media_source_root );
	staticberg_source_import_test_assert( 'Updated portable alt text' === get_post_meta( $imported_media_id, '_wp_attachment_image_alt', true ), 'An incoming media alt-text edit was not applied to its existing attachment.' );
	update_post_meta( $imported_media_id, '_wp_attachment_image_alt', 'Local portable alt text' );
	$metadata_source_checkout = $temporary_root . '/metadata-source-checkout';
	( new PortableSourceWriter() )->write( $metadata_source_checkout, $source, null, $media_source_root . '/public' );
	$metadata_export_path = $temporary_root . '/media-metadata-export';
	( new PortableSourceExporter() )->export( $metadata_source_checkout, $metadata_export_path );
	$metadata_export = ( new PortableSourceReader() )->read( $metadata_export_path );
	staticberg_source_import_test_assert( 'Local portable alt text' === $metadata_export['entities']['media'][0]['altText'], 'A local attachment metadata edit was not exported.' );
	$local_media_file = get_attached_file( $imported_media_id );
	file_put_contents( $local_media_file, 'Workspace-only media bytes.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Simulate a local-only attachment edit.
	$importer->import( $source, $media_source_root );
	staticberg_source_import_test_assert( hash_equals( 'Workspace-only media bytes.', file_get_contents( $local_media_file ) ), 'Import overwrote local-only attachment bytes when the source had not changed.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the fixture attachment to verify local-only edit preservation.
	copy( $media_path, $local_media_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- Restore fixture bytes before later integration checks.
	$rollback_media_root = $temporary_root . '/media-rollback-source';
	wp_mkdir_p( $rollback_media_root . '/public' );
	file_put_contents( $rollback_media_root . '/public/changed-media.txt', 'transactional media update' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create an incoming media version for direct rollback coverage.
	$rollback_media_post        = get_post( $imported_media_id );
	$rollback_media_meta_exists = metadata_exists( 'post', $imported_media_id, '_wp_attachment_metadata' );
	$rollback_media_meta        = get_post_meta( $imported_media_id, '_wp_attachment_metadata', true );
	$rollback_media_bytes       = file_get_contents( $local_media_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Capture the small test attachment for byte rollback assertions.
	$rollback_media_record      = array(
		'id'          => $media_id,
		'path'        => 'changed-media.txt',
		'altText'     => (string) get_post_meta( $imported_media_id, '_wp_attachment_image_alt', true ),
		'caption'     => (string) get_post( $imported_media_id )->post_excerpt,
		'description' => (string) get_post( $imported_media_id )->post_content,
	);
	$media_state                = array(
		'created'  => array(),
		'mappings' => array(),
	);
	$media_importer             = new PortableMediaImporter();
	$media_importer->apply( array( 'media' => array( $rollback_media_record ) ), $rollback_media_root, $media_state );
	staticberg_source_import_test_assert( ( get_post( $imported_media_id )->post_mime_type ?? '' ) === 'text/plain', 'A source media extension change did not update the attachment MIME type.' );
	update_post_meta( $imported_media_id, '_wp_attachment_metadata', array( 'file' => 'transaction-mutated-metadata' ) );
	staticberg_source_import_test_assert( $media_importer->rollback( $media_state ), 'The direct media rollback operation reported failure.' );
	$restored_media_post = get_post( $imported_media_id );
	staticberg_source_import_test_assert( $rollback_media_post instanceof WP_Post && $restored_media_post instanceof WP_Post && $rollback_media_post->post_mime_type === $restored_media_post->post_mime_type, 'Media rollback did not restore the original attachment MIME type.' );
	staticberg_source_import_test_assert( is_string( $rollback_media_bytes ) && hash_equals( $rollback_media_bytes, file_get_contents( $local_media_file ) ), 'Media rollback did not restore the original attachment bytes.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the test attachment after rollback.
	staticberg_source_import_test_assert( metadata_exists( 'post', $imported_media_id, '_wp_attachment_metadata' ) === $rollback_media_meta_exists && get_post_meta( $imported_media_id, '_wp_attachment_metadata', true ) === $rollback_media_meta, 'Media rollback did not restore the original attachment metadata.' );

	$source_checkout = $temporary_root . '/source';
	$output_tree     = $temporary_root . '/exported';
	( new PortableSourceWriter() )->write( $source_checkout, $source, null, $media_source_root . '/public' );
	$storage = new PortableSourceStorage();
	$storage->store( $source_checkout );
	$stored_source = ( new PortableSourceReader() )->read( $storage->active_directory() );
	staticberg_source_import_test_assert( $stored_source['configuration']['site']['id'] === $source['configuration']['site']['id'], 'Private source storage did not publish the validated snapshot.' );
	$rotated_source   = $source;
	$rotated_checkout = $temporary_root . '/rotated-source';
	( new PortableSourceWriter() )->write( $rotated_checkout, $rotated_source, null, $media_source_root . '/public' );
	file_put_contents( $rotated_checkout . '/public/snapshot-marker.txt', 'rotated' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Distinguish the next retained snapshot without changing imported WordPress data.
	$storage->store( $rotated_checkout );
	staticberg_source_import_test_assert( 'rotated' === file_get_contents( $storage->active_directory() . '/public/snapshot-marker.txt' ), 'Private source storage did not rotate an existing snapshot.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the marker from the validated retained snapshot.
	if ( function_exists( 'proc_open' ) ) {
		$concurrent_sources = array();
		foreach ( array( 'Concurrent source A', 'Concurrent source B' ) as $index => $marker ) {
			$concurrent_source    = $source;
			$concurrent_sources[] = $temporary_root . '/concurrent-source-' . $index;
			( new PortableSourceWriter() )->write( end( $concurrent_sources ), $concurrent_source, null, $media_source_root . '/public' );
			file_put_contents( end( $concurrent_sources ) . '/public/snapshot-marker.txt', $marker ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Give each concurrent snapshot a distinct source-local marker.
		}
		$gate_path    = $temporary_root . '/snapshot-store-gate';
		$ready_prefix = $temporary_root . '/snapshot-store-ready-';
		$worker_path  = $temporary_root . '/snapshot-store-worker.php';
		$worker_code  = <<<'PHP'
<?php
define( 'STATICBERG_PRIVATE_DIR', $argv[4] );
require $argv[5];
file_put_contents( $argv[3], 'ready' );
$deadline = microtime( true ) + 10;
while ( ! file_exists( $argv[2] ) && microtime( true ) < $deadline ) {
	usleep( 10000 );
}
try {
	( new \Staticberg\PortableSource\PortableSourceStorage() )->store( $argv[1] );
	exit( 0 );
} catch ( \Throwable $exception ) {
	fwrite( STDERR, $exception->getMessage() );
	exit( 1 );
}
PHP;
		file_put_contents( $worker_path, $worker_code ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write the isolated worker used by this concurrency integration check.
		$workers = array();
		foreach ( $concurrent_sources as $index => $concurrent_source_path ) {
			$pipes  = array();
			$worker = proc_open( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Independent processes are required because wp-env does not provide pcntl_fork.
				array( PHP_BINARY, $worker_path, $concurrent_source_path, $gate_path, $ready_prefix . $index, STATICBERG_PRIVATE_DIR, ABSPATH . 'wp-load.php' ),
				array(
					0 => array( 'pipe', 'r' ),
					1 => array( 'pipe', 'w' ),
					2 => array( 'pipe', 'w' ),
				),
				$pipes
			);
			if ( ! is_resource( $worker ) ) {
				throw new RuntimeException( 'A concurrent snapshot worker could not be started.' );
			}
			$workers[] = array(
				'process' => $worker,
				'pipes'   => $pipes,
			);
		}
		$deadline = microtime( true ) + 10;
		while ( ( ! file_exists( $ready_prefix . '0' ) || ! file_exists( $ready_prefix . '1' ) ) && microtime( true ) < $deadline ) {
			usleep( 10000 );
		}
		file_put_contents( $gate_path, 'go' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Release both concurrent snapshot writers together.
		foreach ( $workers as $worker ) {
			fclose( $worker['pipes'][0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the unused worker standard-input pipe.
			$worker_output = stream_get_contents( $worker['pipes'][1] );
			$worker_error  = stream_get_contents( $worker['pipes'][2] );
			fclose( $worker['pipes'][1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Read and close worker standard output.
			fclose( $worker['pipes'][2] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Read and close worker standard error.
			$worker_status = proc_close( $worker['process'] );
			staticberg_source_import_test_assert( 0 === $worker_status, 'A concurrent snapshot writer failed: ' . $worker_error . $worker_output );
		}
		$concurrent_marker = file_get_contents( $storage->active_directory() . '/public/snapshot-marker.txt' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the winning test marker from the retained snapshot.
		staticberg_source_import_test_assert( in_array( $concurrent_marker, array( 'Concurrent source A', 'Concurrent source B' ), true ), 'Concurrent snapshot writes left a partial or invalid active source.' );
	}
	$new_page_id = wp_insert_post(
		array(
			'post_content' => '<!-- wp:paragraph --><p>New linked content</p><!-- /wp:paragraph -->',
			'post_name'    => 'staticberg-new-' . strtolower( str_replace( '-', '', wp_generate_uuid4() ) ),
			'post_status'  => 'publish',
			'post_title'   => 'New Linked Page',
			'post_type'    => 'page',
		),
		true
	);
	staticberg_source_import_test_assert( is_int( $new_page_id ) && $new_page_id > 0, 'A new linked page could not be created.' );
	$new_page_source_id = get_post_meta( $new_page_id, '_staticberg_source_id', true );
	staticberg_source_import_test_assert( is_string( $new_page_source_id ) && wp_is_uuid( $new_page_source_id, 4 ), 'Newly published linked content did not receive a portable ID.' );
	$new_upload = wp_upload_bits( 'source-linked-media.txt', null, 'New linked attachment bytes.' );
	staticberg_source_import_test_assert( empty( $new_upload['error'] ) && ! empty( $new_upload['file'] ), 'A new source-media fixture could not be uploaded.' );
	$new_media_id = wp_insert_attachment(
		array(
			'post_mime_type' => 'text/plain',
			'post_title'     => 'Source linked media',
			'post_status'    => 'inherit',
		),
		$new_upload['file']
	);
	staticberg_source_import_test_assert( is_int( $new_media_id ) && 0 < $new_media_id, 'A newly uploaded source-media fixture could not be registered.' );
	$upload_relative    = (string) get_post_meta( $new_media_id, '_wp_attached_file', true );
	$upload_directory   = dirname( $upload_relative );
	$generated_filename = 'source-linked-media-150x150.txt';
	wp_update_attachment_metadata(
		$new_media_id,
		array(
			'file'  => $upload_relative,
			'sizes' => array( 'portable-test' => array( 'file' => $generated_filename ) ),
		)
	);
	$generated_url = trailingslashit( wp_upload_dir()['baseurl'] ) . ( '.' === $upload_directory ? '' : $upload_directory . '/' ) . $generated_filename;
	wp_update_post(
		array(
			'ID'           => $new_page_id,
			'post_content' => '<div style="background-image:url(' . esc_url_raw( $generated_url ) . ')">Download</div><script>const portableAsset = "' . esc_url_raw( $generated_url ) . '";</script>',
		)
	);
	$excluded_page_id = wp_insert_post(
		array(
			'post_content' => 'Explicitly excluded content.',
			'post_name'    => 'staticberg-excluded-' . strtolower( str_replace( '-', '', wp_generate_uuid4() ) ),
			'post_status'  => 'publish',
			'post_title'   => 'Excluded Linked Page',
			'post_type'    => 'page',
		),
		true
	);
	staticberg_source_import_test_assert( is_int( $excluded_page_id ) && $excluded_page_id > 0, 'An excluded test page could not be created.' );
	( new PortableIdMapper() )->set_export_excluded( $excluded_page_id, true );

	wp_update_post(
		array(
			'ID'           => $imported_page_id,
			'post_content' => '<!-- wp:paragraph --><p>Workspace export edit</p><!-- /wp:paragraph --><a href="' . esc_url_raw( home_url( '/portable-route/?ref=workspace#section' ) ) . '">Internal</a><img src="' . esc_url_raw( wp_get_attachment_url( $imported_media_id ) ) . '" />',
		)
	);
	wp_update_term(
		$category_mapping['term_id'],
		'category',
		array( 'description' => 'Workspace category edit.' )
	);
	$workspace_global_style_config                            = json_decode( get_post( $global_style_post_id )->post_content, true );
	$workspace_global_style_config['styles']['color']['text'] = '#998877';
	wp_update_post(
		array(
			'ID'           => $global_style_post_id,
			'post_content' => wp_json_encode( $workspace_global_style_config ),
		)
	);
	wp_update_post(
		array(
			'ID'           => $template_post_id,
			'post_content' => '<!-- wp:paragraph --><p>Workspace template edit</p><!-- /wp:paragraph -->',
		)
	);
	wp_update_post(
		array(
			'ID'           => $navigation_post_id,
			'post_content' => '<!-- wp:navigation-link {"id":' . $imported_page_id . ',"label":"Local","url":"/local"} /-->',
		)
	);
	$conflicting_navigation_source = $source;
	$conflicting_navigation_source['themeCustomizations']['navigation']['menus'][0]['content'] = '<!-- wp:navigation-link {"label":"Source","url":"/source"} /-->';
	$navigation_conflict_detected = false;
	try {
		$importer->import( $conflicting_navigation_source, $media_source_root );
	} catch ( InvalidArgumentException $exception ) {
		$navigation_conflict_detected = str_contains( $exception->getMessage(), 'navigation menus have conflicting' );
	}
	staticberg_source_import_test_assert( $navigation_conflict_detected, 'Divergent source and workspace navigation edits were not rejected.' );
	staticberg_source_import_test_assert( str_contains( get_post( $navigation_post_id )->post_content, 'Local' ), 'Rejecting a navigation conflict overwrote the local menu.' );
	$pattern_only_upload = wp_upload_bits( 'pattern-only-' . strtolower( str_replace( '-', '', wp_generate_uuid4() ) ) . '.txt', null, 'Pattern-only media bytes.' );
	staticberg_source_import_test_assert( empty( $pattern_only_upload['error'] ) && ! empty( $pattern_only_upload['file'] ), 'The pattern-only media fixture could not be written.' );
	$pattern_only_media_id = wp_insert_attachment(
		array(
			'post_mime_type' => 'text/plain',
			'post_title'     => 'Pattern-only media',
			'post_status'    => 'inherit',
		),
		$pattern_only_upload['file']
	);
	staticberg_source_import_test_assert( is_int( $pattern_only_media_id ) && 0 < $pattern_only_media_id, 'The pattern-only media attachment could not be created.' );
	$synced_pattern_post_ids = get_posts(
		array(
			'post_type'      => 'wp_block',
			'post_status'    => 'publish',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'meta_key'       => '_staticberg_source_pattern_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Resolve the fixture's linked pattern by stable source UUID.
			'meta_value'     => $synced_pattern_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Exact stable pattern ID lookup for the media-reference fixture.
		)
	);
	$synced_pattern_post_id  = (int) ( $synced_pattern_post_ids[0] ?? 0 );
	staticberg_source_import_test_assert( 0 < $synced_pattern_post_id, 'The linked pattern for the media-only reference test could not be found.' );
	wp_update_post(
		array(
			'ID'           => $synced_pattern_post_id,
			'post_content' => get_post( $synced_pattern_post_id )->post_content . '<!-- wp:image {"url":"' . wp_get_attachment_url( $pattern_only_media_id ) . '"} /-->',
		)
	);
	file_put_contents( $local_media_path, 'Workspace media byte edit.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Simulate a local media edit for source export coverage.
	$export = ( new PortableSourceExporter() )->export( $source_checkout, $output_tree );
	staticberg_source_import_test_assert( 1 === $export['updated'] && 1 === $export['created'], sprintf( 'Export did not include the workspace edit and newly published linked page (created=%d, updated=%d, unchanged=%d).', $export['created'], $export['updated'], $export['unchanged'] ) );
	$exported_source              = ( new PortableSourceReader() )->read( $output_tree );
	$exported_synced_pattern      = array_values( array_filter( $exported_source['patterns']['patterns'], static fn( array $pattern ): bool => $synced_pattern_id === $pattern['id'] ) )[0] ?? array();
	$pattern_only_media_reference = get_post_meta( $pattern_only_media_id, '_staticberg_source_media_id', true );
	staticberg_source_import_test_assert( is_string( $pattern_only_media_reference ) && str_contains( $exported_synced_pattern['content'] ?? '', 'staticberg-media://' . $pattern_only_media_reference ), 'Media referenced only by a synced pattern was not assigned a portable reference during export.' );
	staticberg_source_import_test_assert( in_array( $pattern_only_media_reference, array_column( $exported_source['entities']['media'] ?? array(), 'id' ), true ), 'Media referenced only by a synced pattern was not included in entities.json.' );
	$new_media_source_id = get_post_meta( $new_media_id, '_staticberg_source_media_id', true );
	staticberg_source_import_test_assert( is_string( $new_media_source_id ) && wp_is_uuid( $new_media_source_id, 4 ), 'Export did not assign a stable portable identity to newly uploaded referenced media.' );
	staticberg_source_import_test_assert( 'New linked attachment bytes.' === file_get_contents( $output_tree . '/public/media/' . $new_media_source_id . '.txt' ), 'Export omitted the bytes of newly uploaded referenced media.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a test-owned source output file.
	staticberg_source_import_test_assert( '#998877' === ( $exported_source['themeCustomizations']['globalStyles']['styles']['color']['text'] ?? '' ), 'Workspace global-style edits were not exported.' );
	staticberg_source_import_test_assert( str_contains( $exported_source['themeCustomizations']['templates']['staticberg-source-template'] ?? '', 'Workspace template edit' ), 'Workspace block-template edits were not exported.' );
	staticberg_source_import_test_assert( str_contains( $exported_source['themeCustomizations']['navigation']['menus'][0]['content'] ?? '', 'Local' ), 'Workspace navigation edits were not exported.' );
	staticberg_source_import_test_assert( str_contains( $exported_source['themeCustomizations']['navigation']['menus'][0]['content'] ?? '', $record['metadata']['id'] ), 'A navigation page ID was not rewritten to its portable content UUID.' );
	staticberg_source_import_test_assert( 'Workspace media byte edit.' === file_get_contents( $output_tree . '/public/images/import-fixture.png' ), 'Workspace attachment-byte edits were not exported to portable public assets.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a test-owned output file, never a remote URL.
	file_put_contents( $local_media_path, $original_attachment_bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Restore the test attachment before import round-trip coverage.
	file_put_contents( $output_tree . '/public/images/import-fixture.png', $media_bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Restore source fixture bytes before round-trip coverage of the importer's deliberate media conflict policy.
	staticberg_source_import_test_assert( 2 === count( $exported_source['pages'] ), 'The exported source does not contain both managed pages.' );
	staticberg_source_import_test_assert( str_contains( $exported_source['pages'][0]['content'], 'staticberg-media://' . $media_id ), 'A local attachment URL was not rewritten to a portable inline media token.' );
	staticberg_source_import_test_assert( str_contains( $exported_source['pages'][0]['content'], '/portable-route/?ref=workspace#section' ) && ! str_contains( $exported_source['pages'][0]['content'], (string) wp_parse_url( home_url(), PHP_URL_HOST ) ), 'A workspace authoring host leaked into exported Gutenberg content.' );
	staticberg_source_import_test_assert( $media_id === $exported_source['pages'][0]['metadata']['featuredMediaId'], 'The exported page lost its portable featured-media reference.' );
	staticberg_source_import_test_assert( array( $author_id ) === ( $exported_source['pages'][0]['metadata']['authorIds'] ?? array() ), 'The mapped author UUID was not exported.' );
	staticberg_source_import_test_assert( $media_id === $exported_source['configuration']['site']['logoMediaId'] && $media_id === $exported_source['configuration']['site']['iconMediaId'], 'Portable site logo/icon references were not preserved on export.' );
	staticberg_source_import_test_assert( 'Workspace title edit' === $exported_source['configuration']['site']['title'], 'The local-only site title was not merged into portable source.' );
	staticberg_source_import_test_assert( '/%category%/%postname%/' === $exported_source['configuration']['site']['settings']['permalinkStructure'], 'The local permalink edit was not merged into portable source.' );
	staticberg_source_import_test_assert( $record_id === $exported_source['configuration']['site']['settings']['frontPageId'], 'The exported front-page setting used a WordPress database ID instead of the portable page UUID.' );
	staticberg_source_import_test_assert(
		'Workspace category edit.' === $exported_source['entities']['categories'][0]['description'],
		'An incoming taxonomy edit was not retained or a local taxonomy edit was not exported.'
	);
	$round_trip             = $importer->import( $exported_source, $output_tree );
	$exported_content_count = count( $exported_source['posts'] ) + count( $exported_source['pages'] );
	staticberg_source_import_test_assert( $exported_content_count === $round_trip['unchanged'], 'Reimporting the exported workspace snapshot changed or duplicated managed content.' );
	$normalized_roundtrip_tree = $temporary_root . '/normalized-roundtrip';
	( new PortableSourceExporter() )->export( $output_tree, $normalized_roundtrip_tree );
	$normalized_roundtrip_source = ( new PortableSourceReader() )->read( $normalized_roundtrip_tree );
	// Source readers order documents by slug; compare stable record identities rather than filesystem order.
	foreach ( array( 'posts', 'pages' ) as $collection ) {
		usort(
			$exported_source[ $collection ],
			static fn( array $left, array $right ): int => strcmp( $left['metadata']['id'], $right['metadata']['id'] )
		);
		usort(
			$normalized_roundtrip_source[ $collection ],
			static fn( array $left, array $right ): int => strcmp( $left['metadata']['id'], $right['metadata']['id'] )
		);
	}
	$roundtrip_differences = array();
	foreach ( array_unique( array_merge( array_keys( $exported_source ), array_keys( $normalized_roundtrip_source ) ) ) as $snapshot_key ) {
		if ( ( $exported_source[ $snapshot_key ] ?? null ) !== ( $normalized_roundtrip_source[ $snapshot_key ] ?? null ) ) {
			$roundtrip_differences[] = $snapshot_key;
		}
	}
	$page_differences = array();
	foreach ( $exported_source['pages'] as $page_index => $exported_page ) {
		$roundtrip_page = $normalized_roundtrip_source['pages'][ $page_index ] ?? array();
		foreach ( array_unique( array_merge( array_keys( $exported_page['metadata'] ), array_keys( $roundtrip_page['metadata'] ?? array() ) ) ) as $metadata_key ) {
			if ( ( $exported_page['metadata'][ $metadata_key ] ?? null ) !== ( $roundtrip_page['metadata'][ $metadata_key ] ?? null ) ) {
				$page_differences[] = sprintf( 'pages[%d].metadata.%s', $page_index, $metadata_key );
			}
		}
		if ( ( $roundtrip_page['content'] ?? null ) !== $exported_page['content'] ) {
			$page_differences[] = sprintf( 'pages[%d].content', $page_index );
		}
	}
	staticberg_source_import_test_assert( staticberg_source_import_test_canonicalize( $exported_source ) === staticberg_source_import_test_canonicalize( $normalized_roundtrip_source ), 'Export, import, and re-export differed in: ' . implode( ', ', array_merge( $roundtrip_differences, $page_differences ) ) . '; exported page IDs: ' . implode( ',', array_column( array_column( $exported_source['pages'], 'metadata' ), 'id' ) ) . '; re-exported page IDs: ' . implode( ',', array_column( array_column( $normalized_roundtrip_source['pages'], 'metadata' ), 'id' ) ) );
	$term_mapper     = new PortableTermMapper();
	$term_backup     = $term_mapper->assignments_for_post( $imported_page_id );
	$featured_backup = (int) get_post_thumbnail_id( $imported_page_id );
	wp_set_object_terms( $imported_page_id, array(), 'category', false );
	wp_set_object_terms( $imported_page_id, array(), 'post_tag', false );
	delete_post_thumbnail( $imported_page_id );
	$removals_export_tree = $temporary_root . '/removals-export';
	( new PortableSourceExporter() )->export( $output_tree, $removals_export_tree );
	$removals_source = ( new PortableSourceReader() )->read( $removals_export_tree );
	$removals_record = array_values( array_filter( $removals_source['pages'], static fn( array $page ): bool => $record_id === $page['metadata']['id'] ) )[0] ?? array();
	staticberg_source_import_test_assert( ! isset( $removals_record['metadata']['termIds'] ) && ! isset( $removals_record['metadata']['featuredMediaId'] ), 'Export resurrected cleared taxonomy terms or a removed featured image from the source record.' );
	wp_set_object_terms( $imported_page_id, $term_backup['category'], 'category', false );
	wp_set_object_terms( $imported_page_id, $term_backup['post_tag'], 'post_tag', false );
	if ( 0 < $featured_backup ) {
		set_post_thumbnail( $imported_page_id, $featured_backup );
	}
	flush_rewrite_rules( true );
	// This fixture uses arbitrary bytes with a .png extension, so avoid WordPress-generated thumbnail URLs during rendering.
	$build_page_backup     = get_post( $imported_page_id );
	$build_new_page_backup = get_post( $new_page_id );
	$build_featured_image  = (int) get_post_thumbnail_id( $imported_page_id );
	$build_site_logo       = get_option( 'site_logo', 0 );
	$build_site_icon       = get_option( 'site_icon', 0 );
	$build_custom_logo     = get_theme_mod( 'custom_logo', 0 );
	delete_post_thumbnail( $imported_page_id );
	wp_update_post(
		array(
			'ID'           => $imported_page_id,
			'post_content' => '<!-- wp:paragraph --><p>Portable build fixture.</p><!-- /wp:paragraph -->',
		)
	);
	wp_update_post(
		array(
			'ID'           => $new_page_id,
			'post_content' => '<!-- wp:paragraph --><p>Portable linked-page build fixture.</p><!-- /wp:paragraph -->',
		)
	);
	set_theme_mod( 'custom_logo', 0 );
	update_option( 'site_icon', 0 );
	$build_output = $temporary_root . '/reconstructed-build';
	$build_result = \Staticberg\Build\BuildService::get_instance()->build( 'https://staticberg.example.test/portable-roundtrip/', $build_output, 'http://wordpress/' );
	foreach ( $build_result['routes'] as $route_path ) {
		staticberg_source_import_test_assert( is_file( $build_output . '/' . $route_path ), 'A reconstructed-site build route was not written: ' . $route_path );
	}
	$guides_term = get_term_by( 'slug', 'guides', 'category' );
	staticberg_source_import_test_assert( $guides_term instanceof WP_Term, 'The round-trip source category was not available for archive route validation.' );
	$guides_archive_path = ( new \Staticberg\Routing\RoutePlanner() )->plan( home_url( '/' ), array( get_term_link( $guides_term ) ) )[0]['path'];
	$guides_route_prefix = substr( $guides_archive_path, 0, -strlen( 'index.html' ) );
	staticberg_source_import_test_assert( in_array( $guides_route_prefix . 'page/2/index.html', $build_result['routes'], true ), 'The reconstructed category archive did not preserve its pagination route.' );
	staticberg_source_import_test_assert( in_array( 'feed.xml', $build_result['routes'], true ) && in_array( 'wp-sitemap.xml', $build_result['routes'], true ), 'The reconstructed build omitted supported feed or sitemap routes.' );
	foreach ( array( $build_page_backup, $build_new_page_backup ) as $post_backup ) {
		if ( $post_backup instanceof WP_Post ) {
			wp_update_post(
				array(
					'ID'                => $post_backup->ID,
					'post_content'      => $post_backup->post_content,
					'post_modified'     => $post_backup->post_modified,
					'post_modified_gmt' => $post_backup->post_modified_gmt,
				)
			);
		}
	}
	if ( 0 < $build_featured_image ) {
		set_post_thumbnail( $imported_page_id, $build_featured_image );
	}
	update_option( 'site_logo', $build_site_logo );
	update_option( 'site_icon', $build_site_icon );
	set_theme_mod( 'custom_logo', $build_custom_logo );
	( new PortableIdMapper() )->set_export_excluded( $excluded_page_id, false );
	$included_tree = $temporary_root . '/included-export';
	( new PortableSourceExporter() )->export( $output_tree, $included_tree );
	$included_source = ( new PortableSourceReader() )->read( $included_tree );
	staticberg_source_import_test_assert( 3 === count( $included_source['pages'] ), 'Removing an explicit exclusion did not include the adopted page on the next export.' );
	$removed_record_id                   = wp_generate_uuid4();
	$expanded_source                     = $exported_source;
	$removed_record                      = $exported_source['pages'][0];
	$removed_record['metadata']['id']    = $removed_record_id;
	$removed_record['metadata']['slug']  = 'staticberg-explicit-remove-' . strtolower( str_replace( '-', '', $removed_record_id ) );
	$removed_record['metadata']['title'] = 'Explicit removal fixture';
	$expanded_source['pages'][]          = $removed_record;
	$added_for_removal                   = $importer->import( $expanded_source, $output_tree );
	staticberg_source_import_test_assert( 1 === $added_for_removal['created'], 'The explicit-removal fixture was not imported.' );
	$removed_post_id = ( new PortableIdMapper() )->find_post_id( $removed_record_id );
	$removed_count   = $importer->remove_records( $exported_source, array( $removed_record_id ) );
	staticberg_source_import_test_assert( 1 === $removed_count, 'The explicit source-removal operation did not delete one managed record.' );
	staticberg_source_import_test_assert( null === get_post( $removed_post_id ), 'The explicit source-removal operation left its mapped WordPress record behind.' );
	$parent_source                                     = $source;
	$parent_record_id                                  = wp_generate_uuid4();
	$parent_record                                     = $source['pages'][0];
	$parent_record['metadata']['id']                   = $parent_record_id;
	$parent_record['metadata']['slug']                 = 'staticberg-parent-' . strtolower( str_replace( '-', '', $parent_record_id ) );
	$parent_record['metadata']['title']                = 'Portable parent page';
	$parent_source['pages'][0]['metadata']['parentId'] = $parent_record_id;
	$parent_source['pages'][]                          = $parent_record;
	$page_templates                                    = get_page_templates();
	if ( array() !== $page_templates ) {
		$template_slug                                     = (string) reset( $page_templates );
		$parent_source['pages'][0]['metadata']['template'] = $template_slug;
	}
	$importer->import( $parent_source, $media_source_root );
	$imported_parent_page_id = ( new PortableIdMapper() )->find_post_id( $parent_record_id );
	$relationship_child_id   = ( new PortableIdMapper() )->find_post_id( $record_id );
	staticberg_source_import_test_assert( (int) get_post( $relationship_child_id )->post_parent === $imported_parent_page_id, 'Portable page parent UUID was not resolved after importing the complete page set.' );
	staticberg_source_import_test_assert( get_page_template_slug( $relationship_child_id ) === ( $parent_source['pages'][0]['metadata']['template'] ?? '' ), 'Portable page template was not applied.' );
	$without_relationships = $parent_source;
	unset( $without_relationships['pages'][0]['metadata']['parentId'], $without_relationships['pages'][0]['metadata']['template'] );
	$importer->import( $without_relationships, $media_source_root );
	staticberg_source_import_test_assert( 0 === (int) get_post( $relationship_child_id )->post_parent, 'Omitting a portable parent did not clear the previously imported parent.' );
	staticberg_source_import_test_assert( '' === get_page_template_slug( $relationship_child_id ), 'Omitting a portable template did not clear the previously imported template.' );
	$importer->import( $parent_source, $media_source_root );
	$local_only_parent_id = wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => 'publish',
			'post_title'  => 'Local-only parent fixture',
			'post_name'   => 'local-only-parent-' . strtolower( str_replace( '-', '', wp_generate_uuid4() ) ),
		)
	);
	wp_update_post(
		array(
			'ID'          => $relationship_child_id,
			'post_parent' => $local_only_parent_id,
		)
	);
	update_post_meta( $relationship_child_id, '_wp_page_template', 'local-only-template.php' );
	$importer->import( $parent_source, $media_source_root );
	staticberg_source_import_test_assert( (int) get_post( $relationship_child_id )->post_parent === (int) $local_only_parent_id, 'A local-only page had its parent reset during re-import.' );
	staticberg_source_import_test_assert( 'local-only-template.php' === get_page_template_slug( $relationship_child_id ), 'A local-only page had its template reset during re-import.' );
	staticberg_source_import_test_relationship_rollback( $importer, $parent_source, $relationship_child_id, $local_only_parent_id, $global_style_post_id, $media_source_root );

	wp_update_post(
		array(
			'ID'           => $imported_page_id,
			'post_content' => '<!-- wp:paragraph --><p>Local edit</p><!-- /wp:paragraph -->',
		)
	);
	$source['pages'][0]['metadata']['title'] = 'Updated again in source';
	$conflict_detected                       = false;
	try {
		$importer->import( $source, $media_source_root );
	} catch ( InvalidArgumentException $exception ) {
		$conflict_detected = str_contains( $exception->getMessage(), 'conflicting local and incoming edits' );
	}
	staticberg_source_import_test_assert( $conflict_detected, 'Divergent local and incoming edits were not rejected.' );
	staticberg_source_import_test_assert( 'Updated by portable source' === get_post( $imported_page_id )->post_title, 'A rejected source conflict changed the local page.' );
	$replacement = $importer->import( $source, $media_source_root, true );
	staticberg_source_import_test_assert( 1 === $replacement['updated'], 'The explicit conflict-replacement operation did not update the mapped page.' );
	staticberg_source_import_test_assert( 'Updated again in source' === get_post( $imported_page_id )->post_title, 'The explicit replacement did not apply the source title.' );
	staticberg_source_import_test_assert( ( new PortablePatternReferences() )->to_portable( ( new PortableMediaReferences() )->to_portable( get_post( $imported_page_id )->post_content ) ) === $source['pages'][0]['content'], 'The explicit replacement did not replace the local block markup.' );
	WP_CLI::success( 'Portable source import integration checks passed.' );
} finally {
	if ( $default_hello_world instanceof WP_Post && is_string( $default_hello_world_status ) ) {
		wp_update_post(
			array(
				'ID'          => $default_hello_world->ID,
				'post_status' => $default_hello_world_status,
			)
		);
	}
	foreach ( $adopted_pattern_post_ids as $adoption_post_id ) {
		wp_delete_post( $adoption_post_id, true );
	}
	if ( 0 !== $imported_page_id ) {
		wp_delete_post( $imported_page_id, true );
	}
	if ( is_int( $new_page_id ) && 0 < $new_page_id ) {
		wp_delete_post( $new_page_id, true );
	}
	if ( is_int( $excluded_page_id ) && 0 < $excluded_page_id ) {
		wp_delete_post( $excluded_page_id, true );
	}
	if ( is_int( $new_media_id ) && 0 < $new_media_id ) {
		wp_delete_attachment( $new_media_id, true );
	}
	if ( is_int( $pattern_only_media_id ) && 0 < $pattern_only_media_id ) {
		wp_delete_attachment( $pattern_only_media_id, true );
	}
	if ( 0 < $imported_parent_page_id ) {
		wp_delete_post( $imported_parent_page_id, true );
	}
	if ( 0 < $local_only_parent_id ) {
		wp_delete_post( $local_only_parent_id, true );
	}
	$term_mapper = new PortableTermMapper();
	foreach ( array(
		'categories' => 'category',
		'tags'       => 'post_tag',
	) as $collection => $taxonomy_name ) {
		foreach ( $source['entities'][ $collection ] as $entity ) {
			$mapping = $term_mapper->find( $entity['id'] );
			if ( null !== $mapping ) {
				wp_delete_term( $mapping['term_id'], $taxonomy_name );
			}
		}
	}
	$test_pattern_ids = array_column( $source['patterns']['patterns'] ?? array(), 'id' );
	foreach ( $test_pattern_ids as $test_pattern_id ) {
		$test_pattern_posts = get_posts(
			array(
				'post_type'      => 'wp_block',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_key'       => '_staticberg_source_pattern_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Clean only patterns created or adopted by this integration fixture.
				'meta_value'     => $test_pattern_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Exact portable pattern UUID owned by this test.
			)
		);
		foreach ( $test_pattern_posts as $test_pattern_post_id ) {
			wp_delete_post( (int) $test_pattern_post_id, true );
		}
	}
	if ( isset( $navigation_post_id ) && 0 < $navigation_post_id ) {
		wp_delete_post( $navigation_post_id, true );
	}
	delete_option( 'staticberg_source_identity' );
	delete_option( 'staticberg_source_settings_baseline' );
	if ( is_int( $test_author_user_id ) && 0 < $test_author_user_id ) {
		wp_delete_user( $test_author_user_id );
	}
	if ( $original_identity_assets_baseline_exists ) {
		update_option( 'staticberg_source_identity_assets_baseline', $original_identity_assets_baseline, false );
	} else {
		delete_option( 'staticberg_source_identity_assets_baseline' );
	}
	if ( $original_global_post instanceof WP_Post ) {
		wp_update_post(
			array(
				'ID'           => $original_global_post_id,
				'post_content' => $original_global_post->post_content,
			)
		);
		if ( $original_global_baseline_exists ) {
			update_post_meta( $original_global_post_id, '_staticberg_source_global_styles_baseline', $original_global_baseline );
		} else {
			delete_post_meta( $original_global_post_id, '_staticberg_source_global_styles_baseline' );
		}
	} elseif ( 0 < $original_global_post_id ) {
		wp_delete_post( $original_global_post_id, true );
	}
	foreach ( array(
		'staticberg-source-template' => 'wp_template',
		'staticberg-source-part'     => 'wp_template_part',
	) as $portable_template_slug => $portable_template_type ) {
		$portable_template = get_block_template( get_stylesheet() . '//' . $portable_template_slug, $portable_template_type );
		if ( $portable_template instanceof WP_Block_Template && 0 < (int) $portable_template->wp_id ) {
			wp_delete_post( (int) $portable_template->wp_id, true );
		}
	}
	if ( 0 < $imported_media_id ) {
		if ( '' !== $local_media_path && '' !== $original_attachment_bytes ) {
			file_put_contents( $local_media_path, $original_attachment_bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Restore the test-owned attachment before deletion.
		}
		wp_delete_attachment( $imported_media_id, true );
	}
	foreach ( $original_site_options as $option_name => $option ) {
		if ( $option['exists'] ) {
			update_option( $option_name, $option['value'] );
		} else {
			delete_option( $option_name );
		}
	}
	set_theme_mod( 'custom_logo', $original_custom_logo );
	$GLOBALS['wp_rewrite']->set_permalink_structure( (string) get_option( 'permalink_structure', '' ) );
	flush_rewrite_rules( true );
	staticberg_source_import_test_remove_tree( $temporary_root );
}
