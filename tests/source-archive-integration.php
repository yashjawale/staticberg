<?php
/**
 * Exercises portable source ZIP creation, round-trip, and traversal rejection in wp-env.
 *
 * @package Staticberg\Tests
 */

use Staticberg\PortableSourceArchive;
use Staticberg\PortableSourceReader;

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
$fixture_path   = '/var/www/html/wp-content/plugins/staticberg/fixtures/source';

try {
	$archives = new PortableSourceArchive();
	$archives->create( $fixture_path, $archive_path );
	$archives->extract( $archive_path, $extract_path );
	$expected = ( new PortableSourceReader() )->read( $fixture_path );
	$actual   = ( new PortableSourceReader() )->read( $extract_path );
	staticberg_source_archive_test_assert( $expected === $actual, 'The portable source ZIP did not round-trip its validated content.' );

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
	foreach ( array( $archive_path, $malicious_path, $symlink_path ) as $temporary_file ) {
		if ( file_exists( $temporary_file ) ) {
			wp_delete_file( $temporary_file );
		}
	}
}
