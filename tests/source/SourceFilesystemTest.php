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
}
