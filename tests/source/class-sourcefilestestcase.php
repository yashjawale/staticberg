<?php
/**
 * Shared temporary-directory handling for source file tests.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\Source\SourceFilesystem;

/**
 * Gives each test a private directory that is removed afterwards.
 */
abstract class SourceFilesTestCase extends TestCase {
	/**
	 * Directory owned by the running test.
	 *
	 * @var string
	 */
	protected string $directory;

	/**
	 * Creates the test's private directory.
	 */
	protected function setUp(): void {
		$this->directory = sys_get_temp_dir() . '/staticberg-test-' . bin2hex( random_bytes( 6 ) );
		SourceFilesystem::make_directory( $this->directory );
	}

	/**
	 * Removes the test's private directory.
	 */
	protected function tearDown(): void {
		SourceFilesystem::remove_tree( $this->directory );
	}

	/**
	 * Writes a file below the test directory.
	 *
	 * @param string $path     Path relative to the test directory.
	 * @param string $contents File contents.
	 */
	protected function put( string $path, string $contents ): void {
		SourceFilesystem::write_file( $this->directory . '/' . $path, $contents );
	}
}
