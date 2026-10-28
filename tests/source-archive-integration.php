<?php
/**
 * Exercises portable source ZIP creation, round-trip, and traversal rejection in wp-env.
 *
 * @package Staticberg\Tests
 */

use Staticberg\PortableSource\PortableSourceArchive;
use Staticberg\PortableSource\PortableMediaSidecar;
use Staticberg\PortableSource\PortableSourceReader;
use Staticberg\PortableSource\PortableSourceWriter;

/**
 * Asserts a source archive integration condition with an actionable message.
 *
 * @param bool   $condition Whether the assertion passed.
 * @param string $message   Failure details.
 * @throws RuntimeException When an integration assertion fails.
 */
function staticberg_source_archive_test_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( esc_html( $message ) );
	}
}

/**
 * Removes only a temporary tree created by this integration test.
 *
 * @param string $path Temporary test directory.
 */
function staticberg_source_archive_test_remove_tree( string $path ): void {
	if ( ! is_dir( $path ) || is_link( $path ) ) {
		return;
	}
	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $iterator as $entry ) {
		if ( $entry->isDir() && ! $entry->isLink() ) {
			rmdir( $entry->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove directories from this integration test's unique temporary tree.
		} else {
			wp_delete_file( $entry->getPathname() );
		}
	}
	rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove this integration test's unique temporary root.
}

$temporary_base = trailingslashit( sys_get_temp_dir() ) . 'staticberg-source-archive-' . wp_generate_password( 12, false );
$archive_path   = $temporary_base . '.zip';
$extract_path   = $temporary_base . '-extracted';
$malicious_path = $temporary_base . '-malicious.zip';
$symlink_path   = $temporary_base . '-symlink.zip';
$media_archive  = $temporary_base . '-media.zip';
$media_source   = $temporary_base . '-media-source';
$media_extract  = $temporary_base . '-media-extracted';
$media_public   = $temporary_base . '-media-public';
$fixture_path   = '/var/www/html/wp-content/plugins/staticberg/fixtures/source';

try {
	$archives = new PortableSourceArchive();
	$archives->create( $fixture_path, $archive_path );
	$archives->extract( $archive_path, $extract_path );
	$expected = ( new PortableSourceReader() )->read( $fixture_path );
	$actual   = ( new PortableSourceReader() )->read( $extract_path );
	staticberg_source_archive_test_assert( $expected === $actual, 'The portable source ZIP did not round-trip its validated content.' );

	$media_id                     = wp_generate_uuid4();
	$media                        = $expected;
	$media['themeCustomizations'] = array(
		'globalStyles' => array(
			'version' => 3,
			'styles'  => array( 'color' => array( 'text' => '#123456' ) ),
		),
		'templates'    => array( 'single' => '<!-- wp:paragraph /-->' ),
		'parts'        => array( 'header' => '<!-- wp:site-title /-->' ),
		'navigation'   => array(
			'formatVersion' => 1,
			'menus'         => array(),
		),
	);
	$media['entities']['media']   = array(
		array(
			'id'      => $media_id,
			'path'    => 'images/archive.svg',
			'altText' => 'Archive fixture image',
		),
	);
	$media['pages'][0]['metadata']['featuredMediaId'] = $media_id;
	$media['dependencies']                            = array(
		'formatVersion'     => 1,
		'wordpressVersion'  => '6.8.3',
		'phpVersion'        => '8.4.13',
		'staticbergVersion' => '1.2.0',
		'buildEnvironment'  => 'staticberg/wp-build:2026.10.1',
		'plugins'           => array(),
	);
	wp_mkdir_p( $media_public . '/images' );
	file_put_contents( $media_public . '/images/archive.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create a test-owned local asset for archive round-trip coverage.
	$theme_directory = $fixture_path . '/themes/reference-theme';
	( new PortableSourceWriter() )->write( $media_source, $media, $theme_directory, $media_public );
	$archives->create( $media_source, $media_archive );
	$archives->extract( $media_archive, $media_extract );
	$media_actual = ( new PortableSourceReader() )->read( $media_extract );
	staticberg_source_archive_test_assert( $media['entities'] === $media_actual['entities'], 'The portable source ZIP did not preserve media records and references.' );
	$media_sidecar_path = $media_extract . '/public/images/archive.svg' . PortableMediaSidecar::SUFFIX;
	staticberg_source_archive_test_assert( is_file( $media_sidecar_path ) && str_contains( (string) file_get_contents( $media_sidecar_path ), 'Archive fixture image' ), 'The portable source ZIP did not preserve the media sidecar.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the local test-owned media sidecar.
	$entities_json = file_get_contents( $media_extract . '/.staticberg/taxonomies.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Confirm media metadata is not duplicated in taxonomies.json.
	staticberg_source_archive_test_assert( is_string( $entities_json ) && ! str_contains( $entities_json, '"media"' ), 'The taxonomy manifest duplicated media metadata instead of using sidecars.' );
	staticberg_source_archive_test_assert( $media['dependencies'] === $media_actual['dependencies'], 'The portable source ZIP did not preserve the dependency lock.' );
	staticberg_source_archive_test_assert( $media['themeCustomizations'] === $media_actual['themeCustomizations'], 'The portable source ZIP did not preserve theme customizations.' );
	staticberg_source_archive_test_assert( $media['pages'][0]['metadata']['featuredMediaId'] === $media_actual['pages'][0]['metadata']['featuredMediaId'] && $media['pages'][0]['content'] === $media_actual['pages'][0]['content'], 'The portable source ZIP did not preserve the featured-media reference or content markup.' );
	$media_bytes = file_get_contents( $media_extract . '/public/images/archive.svg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a test-owned local file, not a remote URL.
	staticberg_source_archive_test_assert( '<svg xmlns="http://www.w3.org/2000/svg"></svg>' === $media_bytes, 'The portable source ZIP did not preserve public media bytes.' );

	$malicious = new ZipArchive();
	staticberg_source_archive_test_assert( true === $malicious->open( $malicious_path, ZipArchive::CREATE | ZipArchive::EXCL ), 'A malicious-path fixture ZIP could not be created.' );
	staticberg_source_archive_test_assert( $malicious->addFromString( '../outside.txt', 'must not escape' ), 'The malicious-path fixture entry could not be added.' );
	staticberg_source_archive_test_assert( $malicious->close(), 'The malicious-path fixture ZIP could not be closed.' );

	$traversal_was_rejected = false;
	try {
		$archives->extract( $malicious_path, $temporary_base . '-rejected' );
	} catch ( InvalidArgumentException $exception ) {
		$traversal_was_rejected = true;
	}
	staticberg_source_archive_test_assert( $traversal_was_rejected, 'The archive extractor accepted a parent-directory traversal entry.' );
	staticberg_source_archive_test_assert( ! file_exists( $temporary_base . '-rejected' ), 'Rejected archive extraction left a destination directory behind.' );

	$symlink_archive = new ZipArchive();
	staticberg_source_archive_test_assert( true === $symlink_archive->open( $symlink_path, ZipArchive::CREATE | ZipArchive::EXCL ), 'A symlink fixture ZIP could not be created.' );
	staticberg_source_archive_test_assert( $symlink_archive->addFromString( 'theme-link', '/tmp/target' ), 'The symlink fixture entry could not be added.' );
	staticberg_source_archive_test_assert( $symlink_archive->setExternalAttributesName( 'theme-link', ZipArchive::OPSYS_UNIX, 0120777 << 16 ), 'The symlink fixture attributes could not be set.' );
	staticberg_source_archive_test_assert( $symlink_archive->close(), 'The symlink fixture ZIP could not be closed.' );

	$symlink_was_rejected = false;
	try {
		$archives->extract( $symlink_path, $temporary_base . '-rejected-symlink' );
	} catch ( InvalidArgumentException $exception ) {
		$symlink_was_rejected = true;
	}
	staticberg_source_archive_test_assert( $symlink_was_rejected, 'The archive extractor accepted a symlink entry.' );
	WP_CLI::success( 'Portable source archive integration checks passed.' );
} finally {
	staticberg_source_archive_test_remove_tree( $extract_path );
	staticberg_source_archive_test_remove_tree( $media_source );
	staticberg_source_archive_test_remove_tree( $media_extract );
	staticberg_source_archive_test_remove_tree( $media_public );
	foreach ( array( $archive_path, $malicious_path, $symlink_path, $media_archive ) as $temporary_file ) {
		if ( file_exists( $temporary_file ) ) {
			wp_delete_file( $temporary_file );
		}
	}
}
