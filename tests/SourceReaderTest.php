<?php
/**
 * Tests reading and validating source directories, including diagnostics that must name the file.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

require_once __DIR__ . '/class-sourcefilestestcase.php';

use Staticberg\Source\SourceException;
use Staticberg\Source\SourceFilesystem;
use Staticberg\Source\SourceReader;

/**
 * Verifies the committed fixture is valid and each kind of broken source fails with a precise error.
 */
final class SourceReaderTest extends SourceFilesTestCase {
	/**
	 * Reads the committed golden fixture.
	 */
	public function test_reads_the_fixture(): void {
		$source = ( new SourceReader() )->read( $this->copy_fixture() );

		$this->assertCount( 11, $source->documents );
		$this->assertCount( 3, $source->categories );
		$this->assertCount( 2, $source->tags );
		$this->assertArrayHasKey( 'public/media/2026/10/photo.png', $source->media );
		$this->assertSame( 'Staticberg fixture', $source->settings['title'] );
	}

	/**
	 * Rejects a directory that is not a source.
	 */
	public function test_requires_site_settings(): void {
		$this->put( 'content/posts/a.html', 'x' );

		$this->assert_failure( 'invalid_file', '.staticberg/site.json' );
	}

	/**
	 * Rejects configuration files that this version does not define instead of ignoring them.
	 */
	public function test_rejects_unknown_configuration_files(): void {
		$this->copy_fixture();
		$this->put( '.staticberg/menus.json', '{}' );

		$this->assert_failure( 'unsupported_file', '.staticberg/menus.json' );
	}

	/**
	 * Names the content file that uses an undefined category.
	 */
	public function test_rejects_undefined_category(): void {
		$this->copy_fixture();
		$this->put( 'content/posts/extra.html', "---\ntitle: Extra\ndate: '2026-01-01T00:00:00Z'\ncategories: [nope]\n---\n<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->\n" );

		$this->assert_failure( 'missing_reference', 'content/posts/extra.html', 'nope' );
	}

	/**
	 * Names the child page whose parent page file is absent.
	 */
	public function test_rejects_missing_parent_page(): void {
		$this->copy_fixture();
		SourceFilesystem::remove_tree( $this->directory . '/content/pages/docs.html' );

		$this->assert_failure( 'missing_reference', 'content/pages/docs/install.html', 'docs' );
	}

	/**
	 * Names the content file that references an upload that is not there.
	 */
	public function test_rejects_missing_media(): void {
		$this->copy_fixture();
		SourceFilesystem::remove_tree( $this->directory . '/public/media/2026/10/photo.png' );
		SourceFilesystem::remove_tree( $this->directory . '/.staticberg/media.json' );

		$this->assert_failure( 'missing_reference', 'content/pages/home.html', 'photo.png' );
	}

	/**
	 * Rejects two files that would collide on a case-insensitive filesystem.
	 */
	public function test_rejects_case_colliding_slugs(): void {
		$this->copy_fixture();
		$this->put( 'content/posts/Older.html', "---\ntitle: Dup\ndate: '2026-01-01T00:00:00Z'\n---\n<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->\n" );

		$this->assert_failure( 'path_collision', 'content/posts/' );
	}

	/**
	 * Explains blocks that point at site entities source cannot carry yet.
	 */
	public function test_rejects_unsupported_block_references(): void {
		$this->copy_fixture();
		$this->put( 'content/posts/reusable.html', "---\ntitle: Reusable\ndate: '2026-01-01T00:00:00Z'\n---\n<!-- wp:block {\"ref\":5} /-->\n" );

		$this->assert_failure( 'unsupported_feature', 'content/posts/reusable.html' );
	}

	/**
	 * Rejects a source that does not say which theme it was written with.
	 */
	public function test_requires_a_theme(): void {
		$this->copy_fixture();
		$this->put( '.staticberg/site.json', '{"formatVersion":1,"site":{}}' );

		$this->assert_failure( 'theme_required', '.staticberg/site.json' );
	}

	/**
	 * Reads a local theme's files and ignores other directories under themes/.
	 */
	public function test_reads_a_local_theme(): void {
		$this->declare_local_theme();
		$this->put( 'themes/mine/style.css', '/* Theme Name: Mine */' );
		$this->put( 'themes/mine/templates/index.html', 'x' );
		$this->put( 'themes/mine/.env', 'SECRET=1' );
		$this->put( 'themes/other/notes.txt', 'x' );

		$source = ( new SourceReader() )->read( $this->directory );

		$this->assertSame( array( 'style.css', 'templates/index.html' ), array_keys( $source->theme_files ) );
	}

	/**
	 * Names the missing directory of a declared local theme.
	 */
	public function test_rejects_missing_local_theme(): void {
		$this->declare_local_theme();

		$this->assert_failure( 'missing_reference', 'themes/mine' );
	}

	/**
	 * Copies the fixture and declares a local theme in it.
	 */
	private function declare_local_theme(): void {
		$this->copy_fixture();
		$this->put( '.staticberg/site.json', '{"formatVersion":1,"theme":{"source":"local","slug":"mine"}}' );
		SourceFilesystem::remove_tree( $this->directory . '/content' );
	}

	/**
	 * Copies the committed fixture into the test directory.
	 *
	 * @return string The directory holding the copy.
	 */
	private function copy_fixture(): string {
		$fixture = dirname( __DIR__ ) . '/fixtures/source';
		foreach ( SourceFilesystem::list_files( $fixture ) as $relative => $absolute ) {
			SourceFilesystem::copy_file( $absolute, $this->directory . '/' . $relative );
		}

		return $this->directory;
	}

	/**
	 * Asserts reading fails with a code, naming the affected file and optionally mentioning a detail.
	 *
	 * @param string $code          Expected error code.
	 * @param string $path_fragment Text the exception's source path must contain.
	 * @param string $detail        Text the message must contain, if any.
	 */
	private function assert_failure( string $code, string $path_fragment, string $detail = '' ): void {
		try {
			( new SourceReader() )->read( $this->directory );
			$this->fail( 'Expected the source to be rejected.' );
		} catch ( SourceException $exception ) {
			$this->assertSame( $code, $exception->get_error_code() );
			$this->assertStringContainsString( $path_fragment, $exception->get_source_path() . ' ' . $exception->getMessage() );
			$this->assertStringContainsString( $detail, $exception->getMessage() );
		}
	}
}
