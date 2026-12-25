<?php
/**
 * Tests deleting a directory tree that changes while it is deleted.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use Staticberg\Source\SourceException;
use Staticberg\Source\SourceFilesystem;

require_once __DIR__ . '/class-sourcefilestestcase.php';
require_once __DIR__ . '/filesystem-overrides.php';

/**
 * Verifies a file written back during deletion does not leave the directory behind.
 */
final class SourceFilesystemTest extends SourceFilesTestCase {
	/**
	 * Stops interfering before the shared cleanup runs.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['staticberg_test_after_unlink'] );
		parent::tearDown();
	}

	/**
	 * Removes a tree although a guard file is written back once, as a concurrent request does.
	 */
	public function test_removes_a_file_that_reappears(): void {
		$this->put( 'private/.htaccess', 'guard' );
		$this->put( 'private/builds/a.zip', 'zip' );
		$rewrites                                = 0;
		$GLOBALS['staticberg_test_after_unlink'] = function ( string $filename ) use ( &$rewrites ): void {
			if ( str_ends_with( $filename, '.htaccess' ) && 0 === $rewrites++ ) {
				$this->put( 'private/.htaccess', 'guard' );
			}
		};

		SourceFilesystem::remove_tree( $this->directory . '/private' );

		$this->assertDirectoryDoesNotExist( $this->directory . '/private' );
		$this->assertSame( 2, $rewrites );
	}

	/**
	 * Still fails, rather than looping or passing, when the file never stops coming back.
	 */
	public function test_reports_a_directory_that_cannot_be_emptied(): void {
		$this->put( 'private/.htaccess', 'guard' );
		$GLOBALS['staticberg_test_after_unlink'] = function (): void {
			$this->put( 'private/.htaccess', 'guard' );
		};

		try {
			SourceFilesystem::remove_tree( $this->directory . '/private' );
			$this->fail( 'Deleting must fail while the file keeps returning.' );
		} catch ( SourceException $exception ) {
			$this->assertSame( 'io_error', $exception->get_error_code() );
		}
	}

	/**
	 * Says whether a copy failed because the file exists or because the folder cannot be written to.
	 */
	public function test_copy_failures_say_what_is_wrong(): void {
		$this->put( 'from.txt', 'new' );
		$this->put( 'taken/to.txt', 'old' );
		$this->assertStringContainsString( 'already exists', $this->copy_failure( 'taken/to.txt' ) );

		$this->put( 'locked/other.txt', 'x' );
		$folder = $this->directory . '/locked';
		chmod( $folder, 0555 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- WordPress is not loaded in unit tests.
		try {
			if ( is_writable( $folder ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- WordPress is not loaded in unit tests.
				$this->markTestSkipped( 'This user can write to a read-only folder.' );
			}
			$this->assertStringContainsString( 'can be written to', $this->copy_failure( 'locked/to.txt' ) );
		} finally {
			chmod( $folder, 0755 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- WordPress is not loaded in unit tests.
		}
	}

	/**
	 * Copies `from.txt` and returns why that failed.
	 *
	 * @param string $to Destination below the test directory.
	 * @return string Failure message.
	 */
	private function copy_failure( string $to ): string {
		try {
			SourceFilesystem::copy_file( $this->directory . '/from.txt', $this->directory . '/' . $to );
		} catch ( SourceException $exception ) {
			return $exception->get_explanation();
		}
		$this->fail( 'The copy must fail.' );
	}
}
