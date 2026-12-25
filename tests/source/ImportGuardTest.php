<?php
/**
 * Tests the checks that run on upload targets before an import changes the site.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use Staticberg\Source\ImportGuard;
use Staticberg\Source\SourceException;

require_once __DIR__ . '/class-sourcefilestestcase.php';

/**
 * Verifies that a taken or unwritable upload path is found without changing anything.
 */
final class ImportGuardTest extends SourceFilesTestCase {
	/**
	 * Accepts a file whose folders do not exist yet, and creates none of them.
	 */
	public function test_accepts_a_new_path_without_creating_it(): void {
		$this->put( 'uploads/keep.txt', 'x' );

		ImportGuard::assert_can_add_file( $this->directory . '/uploads', '2026/10/photo.png', 'public/media/2026/10/photo.png' );

		$this->assertDirectoryDoesNotExist( $this->directory . '/uploads/2026' );
	}

	/**
	 * Refuses a path that is taken.
	 */
	public function test_refuses_an_existing_file(): void {
		$this->put( 'uploads/2026/10/photo.png', 'leftover' );

		$this->assertRefused( 'site_not_empty', 'A file already exists' );
	}

	/**
	 * Names the folder that cannot be written to from the uploads folder down.
	 */
	public function test_names_an_unwritable_folder_without_its_server_path(): void {
		$this->put( 'uploads/2026/10/other.png', 'x' );
		$folder = $this->directory . '/uploads/2026/10';
		chmod( $folder, 0555 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- WordPress is not loaded in unit tests.

		try {
			if ( is_writable( $folder ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- WordPress is not loaded in unit tests.
				$this->markTestSkipped( 'This user can write to a read-only folder.' );
			}

			$this->assertRefused( 'io_error', 'the folder "uploads/2026/10"' );
		} finally {
			chmod( $folder, 0755 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- WordPress is not loaded in unit tests.
		}
	}

	/**
	 * A file where a folder is needed also stops the upload.
	 */
	public function test_refuses_a_file_in_place_of_a_folder(): void {
		$this->put( 'uploads/2026', 'not a folder' );

		$this->assertRefused( 'io_error', 'the folder "uploads/2026"' );
	}

	/**
	 * Names the source file, not the server path, when copying fails.
	 */
	public function test_a_failed_copy_names_the_source_file(): void {
		$this->put( 'from.png', 'new' );
		$this->put( 'uploads/photo.png', 'old' );

		try {
			ImportGuard::copy_file( $this->directory . '/from.png', $this->directory . '/uploads/photo.png', 'public/media/photo.png' );
			$this->fail( 'An existing file must not be overwritten.' );
		} catch ( SourceException $exception ) {
			$this->assertSame( 'public/media/photo.png', $exception->get_source_path() );
			$this->assertStringNotContainsString( $this->directory, $exception->getMessage() );
		}
	}

	/**
	 * Asserts that the photo's upload path is refused.
	 *
	 * @param string $code    Expected error code.
	 * @param string $message Text the message must contain.
	 */
	private function assertRefused( string $code, string $message ): void {
		try {
			ImportGuard::assert_can_add_file( $this->directory . '/uploads', '2026/10/photo.png', 'public/media/2026/10/photo.png' );
			$this->fail( 'The path must be refused.' );
		} catch ( SourceException $exception ) {
			$this->assertSame( $code, $exception->get_error_code() );
			$this->assertStringContainsString( $message, $exception->getMessage() );
			$this->assertStringNotContainsString( $this->directory, $exception->getMessage() );
		}
	}
}
