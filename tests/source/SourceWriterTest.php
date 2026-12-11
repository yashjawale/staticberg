<?php
/**
 * Tests writing source snapshots.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

require_once __DIR__ . '/class-sourcefilestestcase.php';

use Staticberg\Source\SourceException;
use Staticberg\Source\SourceFilesystem;
use Staticberg\Source\SourceWriter;

/**
 * Verifies the writer creates nested files, copies media, and refuses collisions and unsafe paths.
 */
final class SourceWriterTest extends SourceFilesTestCase {
	/**
	 * Writes text and copies files into nested directories.
	 */
	public function test_writes_and_copies_files(): void {
		$this->put( 'input.bin', "\x00\x01binary" );
		$writer = new SourceWriter( $this->directory . '/out' );
		$writer->write( 'content/pages/docs/install.html', 'hello' );
		$writer->copy( 'public/media/a.png', $this->directory . '/input.bin' );

		$this->assertSame( 'hello', SourceFilesystem::read_file( $this->directory . '/out/content/pages/docs/install.html' ) );
		$this->assertSame( "\x00\x01binary", SourceFilesystem::read_file( $this->directory . '/out/public/media/a.png' ) );
	}

	/**
	 * Detects two entities writing one path, including a difference only in letter case.
	 */
	public function test_rejects_collisions_including_case_only_differences(): void {
		$writer = new SourceWriter( $this->directory . '/out' );
		$writer->write( 'content/posts/Hello.html', 'a' );

		try {
			$writer->write( 'content/posts/hello.html', 'b' );
			$this->fail( 'Expected a path_collision exception.' );
		} catch ( SourceException $exception ) {
			$this->assertSame( 'path_collision', $exception->get_error_code() );
			$this->assertStringStartsWith( 'content/posts/hello.html', $exception->getMessage() );
			$this->assertStringContainsString( 'content/posts/Hello.html', $exception->getMessage() );
		}
		$this->assertSame( 'a', SourceFilesystem::read_file( $this->directory . '/out/content/posts/Hello.html' ) );
	}

	/**
	 * Refuses to write outside the snapshot root.
	 */
	public function test_rejects_traversal(): void {
		$this->expectException( SourceException::class );

		( new SourceWriter( $this->directory . '/out' ) )->write( '../escape.txt', 'x' );
	}
}
