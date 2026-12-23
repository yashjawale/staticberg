<?php
/**
 * Tests packaging static output as a ZIP.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use Staticberg\Build\OutputPackager;
use Staticberg\Build\RenderException;
use Staticberg\Source\SourceFilesystem;

require_once dirname( __DIR__ ) . '/source/class-sourcefilestestcase.php';

/**
 * Verifies that only complete, safe output becomes an archive.
 */
final class OutputPackagerTest extends SourceFilesTestCase {
	/**
	 * Packs every output file at the archive root.
	 */
	public function test_packs_output_files_at_the_archive_root(): void {
		$this->put( 'site/index.html', '<p>Home</p>' );
		$this->put( 'site/feed/index.html', '<rss/>' );

		OutputPackager::get_instance()->create_zip( $this->directory . '/site', $this->directory . '/site.zip' );

		$archive = new \ZipArchive();
		$this->assertTrue( $archive->open( $this->directory . '/site.zip' ) );
		$this->assertSame( '<p>Home</p>', $archive->getFromName( 'index.html' ) );
		$this->assertSame( '<rss/>', $archive->getFromName( 'feed/index.html' ) );
		$this->assertSame( 2, $archive->count() );
		$archive->close();
	}

	/**
	 * Packs a large output over several steps, restarting cleanly from the first one.
	 */
	public function test_packs_output_in_steps(): void {
		for ( $file = 0; $file < 450; ++$file ) {
			$this->put( "site/page-{$file}/index.html", 'page ' . $file );
		}
		$this->put( 'site.zip', 'left behind by a killed step' );
		$packager = OutputPackager::get_instance();

		$offset = 0;
		$steps  = 0;
		do {
			$offset = $packager->add_to_zip( $this->directory . '/site', $this->directory . '/site.zip', $offset );
			++$steps;
		} while ( null !== $offset );

		$this->assertSame( 3, $steps );
		$archive = new \ZipArchive();
		$this->assertTrue( $archive->open( $this->directory . '/site.zip' ) );
		$this->assertSame( 450, $archive->count() );
		$this->assertSame( 'page 449', $archive->getFromName( 'page-449/index.html' ) );
		$archive->close();
	}

	/**
	 * Fails on an empty directory, for which ZipArchive would silently write no file.
	 */
	public function test_rejects_empty_output(): void {
		SourceFilesystem::make_directory( $this->directory . '/site' );

		$this->assert_packaging_fails( 'empty_output' );
	}

	/**
	 * Refuses a symlink, which could pull a file from outside the output into the archive.
	 */
	public function test_rejects_symlinks_and_removes_the_partial_archive(): void {
		$this->put( 'site/index.html', '<p>Home</p>' );
		$this->put( 'outside.txt', 'private' );
		symlink( $this->directory . '/outside.txt', $this->directory . '/site/leak.txt' );

		$this->assert_packaging_fails( 'unsafe_output_path' );
		$this->assertFileDoesNotExist( $this->directory . '/site.zip' );
	}

	/**
	 * Refuses to overwrite an existing archive.
	 */
	public function test_rejects_an_existing_archive_path(): void {
		$this->put( 'site/index.html', '<p>Home</p>' );
		$this->put( 'site.zip', 'existing' );

		$this->assert_packaging_fails( 'zip_failed' );
		$this->assertSame( 'existing', file_get_contents( $this->directory . '/site.zip' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a local test fixture without WordPress loaded.
	}

	/**
	 * Packages `site/` into `site.zip` and asserts the failure code.
	 *
	 * @param string $error_code Expected RenderException code.
	 */
	private function assert_packaging_fails( string $error_code ): void {
		try {
			OutputPackager::get_instance()->create_zip( $this->directory . '/site', $this->directory . '/site.zip' );
		} catch ( RenderException $exception ) {
			$this->assertSame( $error_code, $exception->get_error_code() );
			return;
		}
		$this->fail( 'Expected a RenderException with code ' . $error_code . '.' );
	}
}
