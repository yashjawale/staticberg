<?php
/**
 * Tests how Pagefind is found and run.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\Build\RenderException;
use Staticberg\Build\SearchIndexer;

/**
 * Runs stand-in shell scripts in place of Pagefind, so no test needs the real program.
 */
final class SearchIndexerTest extends TestCase {
	/**
	 * Directory of this test's files.
	 *
	 * @var string
	 */
	private string $directory = '';

	/**
	 * Environment as it was.
	 *
	 * @var array<string, string|false>
	 */
	private array $environment = array();

	/**
	 * Creates a scratch directory and remembers the environment.
	 */
	protected function setUp(): void {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			$this->markTestSkipped( 'The stand-in program is a shell script.' );
		}
		$this->directory = sys_get_temp_dir() . '/staticberg-search-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->directory . '/site', 0700, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Test fixture without WordPress.
		foreach ( array( 'PATH', SearchIndexer::BINARY ) as $name ) {
			$this->environment[ $name ] = getenv( $name );
		}
		$this->set_environment( SearchIndexer::BINARY, false );
	}

	/**
	 * Restores the environment and removes the scratch files.
	 */
	protected function tearDown(): void {
		foreach ( $this->environment as $name => $value ) {
			$this->set_environment( $name, $value );
		}
		foreach ( array_merge( (array) glob( $this->directory . '/site/*' ), (array) glob( $this->directory . '/*' ) ) as $path ) {
			is_dir( (string) $path ) ? rmdir( (string) $path ) : unlink( (string) $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.unlink_unlink -- Test cleanup without WordPress.
		}
		if ( '' !== $this->directory ) {
			rmdir( $this->directory ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test cleanup without WordPress.
		}
	}

	/**
	 * Confirms the program is found on the PATH, preferring the extended release.
	 */
	public function test_the_program_is_found_on_the_path(): void {
		$this->write_program( 'pagefind', 'exit 0' );
		$extended = $this->write_program( 'pagefind_extended', 'exit 0' );
		$this->set_environment( 'PATH', $this->directory );

		$this->assertSame( $extended, ( new SearchIndexer() )->binary() );
	}

	/**
	 * Confirms a configured path that is wrong fails instead of falling back to another copy.
	 */
	public function test_a_wrong_configured_path_is_not_replaced_by_another_copy(): void {
		$this->write_program( 'pagefind', 'exit 0' );
		$this->set_environment( 'PATH', $this->directory );
		$this->set_environment( SearchIndexer::BINARY, $this->directory . '/missing' );

		$this->assertFalse( ( new SearchIndexer() )->is_available() );
	}

	/**
	 * Confirms a server without Pagefind is reported with a stable code.
	 */
	public function test_a_missing_program_has_a_stable_code(): void {
		$this->set_environment( 'PATH', $this->directory );

		try {
			( new SearchIndexer() )->binary();
			$this->fail( 'Expected a missing program to be reported.' );
		} catch ( RenderException $exception ) {
			$this->assertSame( 'search_indexer_unavailable', $exception->get_error_code() );
		}
	}

	/**
	 * Confirms the program runs inside the output directory and is told where to write.
	 */
	public function test_the_site_is_indexed_from_inside_the_output_directory(): void {
		$program = $this->write_program( 'pagefind', 'echo "$@" > arguments' );

		( new SearchIndexer() )->index( $this->directory . '/site', $program );

		$this->assertSame( "--site . --output-subdir pagefind\n", file_get_contents( $this->directory . '/site/arguments' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a local test file.
	}

	/**
	 * Confirms a failing run stops the build and keeps what the program said.
	 */
	public function test_a_failing_program_is_reported_with_its_output(): void {
		$program = $this->write_program( 'pagefind', 'echo "nothing to index" >&2; exit 1' );

		$this->expectException( RenderException::class );
		$this->expectExceptionMessage( 'nothing to index' );
		( new SearchIndexer() )->index( $this->directory . '/site', $program );
	}

	/**
	 * Confirms a run that hangs is stopped.
	 */
	public function test_a_hanging_program_is_stopped(): void {
		// `exec` so that stopping the script stops the sleep too.
		$program = $this->write_program( 'pagefind', 'exec sleep 30' );

		$this->expectException( RenderException::class );
		$this->expectExceptionMessage( 'did not finish' );
		( new SearchIndexer( 1 ) )->index( $this->directory . '/site', $program );
	}

	/**
	 * Writes an executable shell script.
	 *
	 * @param string $name Program name.
	 * @param string $body Shell commands.
	 * @return string Its path.
	 */
	private function write_program( string $name, string $body ): string {
		$path = $this->directory . '/' . $name;
		file_put_contents( $path, "#!/bin/sh\n" . $body . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture without WordPress.
		chmod( $path, 0700 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Makes the test program executable.

		return $path;
	}

	/**
	 * Sets or removes an environment variable.
	 *
	 * @param string       $name  Variable.
	 * @param string|false $value Value, or false to remove it.
	 */
	private function set_environment( string $name, string|false $value ): void {
		putenv( false === $value ? $name : $name . '=' . $value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- The code under test reads the environment.
	}
}
