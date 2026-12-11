<?php
/**
 * Tests source ZIP creation and safe extraction.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

require_once __DIR__ . '/class-sourcefilestestcase.php';

use Staticberg\Source\SourceArchive;
use Staticberg\Source\SourceException;
use Staticberg\Source\SourceFilesystem;

/**
 * Verifies ZIPs round-trip and hostile archives are rejected without leaving files behind.
 */
final class SourceArchiveTest extends SourceFilesTestCase {
	/**
	 * Zips a tree, including dot directories, and extracts an identical tree.
	 */
	public function test_round_trips_a_directory(): void {
		$this->put( 'src/.staticberg/site.json', '{}' );
		$this->put( 'src/content/posts/a.html', 'body' );
		$this->put( 'src/public/media/photo.png', "\x89PNG\x00" );

		SourceArchive::create( $this->directory . '/src', $this->directory . '/source.zip' );
		SourceArchive::extract( $this->directory . '/source.zip', $this->directory . '/extracted' );

		$this->assertSame(
			array_keys( SourceFilesystem::list_files( $this->directory . '/src' ) ),
			array_keys( SourceFilesystem::list_files( $this->directory . '/extracted' ) )
		);
		$this->assertSame( "\x89PNG\x00", SourceFilesystem::read_file( $this->directory . '/extracted/public/media/photo.png' ) );
	}

	/**
	 * Extracts only the entries a mapping keeps, so unsafe entries elsewhere in a package are never touched.
	 */
	public function test_extracts_a_mapped_subset(): void {
		$this->build_zip(
			function ( \ZipArchive $zip ): void {
				$zip->addFromString( 'repo-abc/theme/style.css', 'css' );
				$zip->addFromString( 'repo-abc/bad:name', 'x' );
			}
		);

		SourceArchive::extract(
			$this->directory . '/source.zip',
			$this->directory . '/extracted',
			static fn( string $name ): ?string => str_starts_with( $name, 'repo-abc/theme/' ) ? substr( $name, 15 ) : null
		);

		$this->assertSame( array( 'style.css' ), array_keys( SourceFilesystem::list_files( $this->directory . '/extracted' ) ) );
	}

	/**
	 * Validates the mapped path, so a mapping cannot turn an entry into a traversal.
	 */
	public function test_extract_validates_mapped_paths(): void {
		$this->build_zip(
			function ( \ZipArchive $zip ): void {
				$zip->addFromString( 'root/../evil.txt', 'evil' );
			}
		);

		try {
			SourceArchive::extract( $this->directory . '/source.zip', $this->directory . '/extracted', static fn( string $name ): string => substr( $name, 5 ) );
			$this->fail( 'Expected the mapped path to be rejected.' );
		} catch ( SourceException $exception ) {
			$this->assertSame( 'invalid_path', $exception->get_error_code() );
		}
		$this->assertFileDoesNotExist( $this->directory . '/evil.txt' );
	}

	/**
	 * Does not overwrite an existing archive.
	 */
	public function test_create_refuses_to_overwrite(): void {
		$this->put( 'src/a.txt', 'a' );
		$this->put( 'source.zip', 'existing' );

		try {
			SourceArchive::create( $this->directory . '/src', $this->directory . '/source.zip' );
			$this->fail( 'Expected an io_error exception.' );
		} catch ( SourceException $exception ) {
			$this->assertSame( 'io_error', $exception->get_error_code() );
		}
		$this->assertSame( 'existing', SourceFilesystem::read_file( $this->directory . '/source.zip' ) );
	}

	/**
	 * Rejects zip-slip entry names without writing anything.
	 */
	public function test_extract_rejects_traversal_entries_and_cleans_up(): void {
		$this->build_zip(
			function ( \ZipArchive $zip ): void {
				$zip->addFromString( 'content/posts/ok.html', 'ok' );
				$zip->addFromString( '../evil.txt', 'evil' );
			}
		);

		$this->assert_extraction_rejected();
		$this->assertFileDoesNotExist( $this->directory . '/evil.txt' );
	}

	/**
	 * Rejects symlink entries, which could point outside the extraction directory.
	 */
	public function test_extract_rejects_symlink_entries(): void {
		$this->build_zip(
			function ( \ZipArchive $zip ): void {
				$zip->addFromString( 'link', '/etc/passwd' );
				$zip->setExternalAttributesName( 'link', \ZipArchive::OPSYS_UNIX, 0120777 << 16 );
			}
		);

		$this->assert_extraction_rejected();
	}

	/**
	 * Rejects entries that differ only in letter case, which would collide on case-insensitive filesystems.
	 */
	public function test_extract_rejects_case_colliding_entries(): void {
		$this->build_zip(
			function ( \ZipArchive $zip ): void {
				$zip->addFromString( 'content/posts/Hello.html', 'a' );
				$zip->addFromString( 'content/posts/hello.html', 'b' );
			}
		);

		$this->assert_extraction_rejected();
	}

	/**
	 * Rejects files that are not ZIP archives.
	 */
	public function test_extract_rejects_non_zip(): void {
		$this->put( 'source.zip', 'not a zip' );

		$this->assert_extraction_rejected();
	}

	/**
	 * Builds `source.zip` in the test directory.
	 *
	 * @param callable(\ZipArchive): void $fill Adds entries to the archive.
	 */
	private function build_zip( callable $fill ): void {
		$zip = new \ZipArchive();
		$zip->open( $this->directory . '/source.zip', \ZipArchive::CREATE );
		$fill( $zip );
		$zip->close();
	}

	/**
	 * Asserts extraction fails with an archive error and leaves no extraction directory.
	 */
	private function assert_extraction_rejected(): void {
		try {
			SourceArchive::extract( $this->directory . '/source.zip', $this->directory . '/extracted' );
			$this->fail( 'Expected the archive to be rejected.' );
		} catch ( SourceException $exception ) {
			$this->assertContains( $exception->get_error_code(), array( 'invalid_archive', 'invalid_path' ) );
		}
		$this->assertDirectoryDoesNotExist( $this->directory . '/extracted' );
	}
}
