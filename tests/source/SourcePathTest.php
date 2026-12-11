<?php
/**
 * Tests the portable source path rules.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Staticberg\Source\SourceException;
use Staticberg\Source\SourcePath;

/**
 * Verifies safe paths are accepted and traversal, reserved names, and oversize names are rejected.
 */
final class SourcePathTest extends TestCase {
	/**
	 * Accepts ordinary, nested, and non-English paths.
	 */
	public function test_accepts_portable_paths(): void {
		SourcePath::assert_safe( 'content/pages/docs/install.html' );
		SourcePath::assert_safe( 'content/posts/日本語-Ünïcode.html' );
		SourcePath::assert_safe( '.staticberg/site.json' );

		$this->addToAssertionCount( 3 );
	}

	/**
	 * Rejects paths that could escape the source root or fail on another operating system.
	 *
	 * @param string $path Unsafe path.
	 */
	#[DataProvider( 'unsafe_paths' )]
	public function test_rejects_unsafe_paths( string $path ): void {
		try {
			SourcePath::assert_safe( $path );
			$this->fail( 'Expected an invalid_path exception.' );
		} catch ( SourceException $exception ) {
			$this->assertSame( 'invalid_path', $exception->get_error_code() );
		}
	}

	/**
	 * Provides unsafe paths.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function unsafe_paths(): array {
		return array(
			'empty'                 => array( '' ),
			'absolute'              => array( '/etc/passwd' ),
			'parent traversal'      => array( 'content/../../etc/passwd' ),
			'dot segment'           => array( 'content/./a.html' ),
			'doubled slash'         => array( 'content//a.html' ),
			'backslash'             => array( 'content\\a.html' ),
			'drive letter'          => array( 'C:/a.html' ),
			'reserved character'    => array( 'content/a?b.html' ),
			'control character'     => array( "content/a\x01.html" ),
			'trailing dot'          => array( 'content/a.' ),
			'trailing space'        => array( 'content/a .html/b ' ),
			'invalid utf8'          => array( "content/\xff.html" ),
			'segment over 200 byte' => array( 'content/' . str_repeat( 'a', 201 ) . '.html' ),
		);
	}
}
