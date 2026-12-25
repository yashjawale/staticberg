<?php
/**
 * Tests the shared URL parser in standalone contexts.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Staticberg\Build\UrlParser;

/**
 * Verifies URL and component parsing through the native fallback.
 */
final class UrlParserTest extends TestCase {
	/**
	 * Parses a URL as a component array or extracts one component.
	 */
	public function test_parses_full_urls_and_components(): void {
		$parsed = UrlParser::parse( 'https://example.test/docs/start/?view=full' );

		$this->assertIsArray( $parsed );
		$this->assertSame( '/docs/start/', $parsed['path'] );
		$this->assertSame( '/docs/start/', UrlParser::parse( 'https://example.test/docs/start/?view=full', PHP_URL_PATH ) );
	}

	/**
	 * Resolves a reference path against a base the way a browser does.
	 *
	 * @param string $reference Reference path.
	 * @param string $base      Base path.
	 * @param string $expected  Resolved path.
	 */
	#[DataProvider( 'resolve_path_cases' )]
	public function test_resolve_path( string $reference, string $base, string $expected ): void {
		$this->assertSame( $expected, UrlParser::resolve_path( $reference, $base ) );
	}

	/**
	 * Lists reference, base, and resolved paths.
	 *
	 * @return array<string, array{string, string, string}> Path cases.
	 */
	public static function resolve_path_cases(): array {
		return array(
			'sibling of a file'       => array( 'b.css', '/a/page.html', '/a/b.css' ),
			'child of a directory'    => array( 'b/', '/a/', '/a/b/' ),
			'parent'                  => array( '../b.css', '/a/c/page.html', '/a/b.css' ),
			'current directory'       => array( './b.css', '/a/page.html', '/a/b.css' ),
			'root relative'           => array( '/b.css', '/a/page.html', '/b.css' ),
			'above the root'          => array( '../../b.css', '/a/page.html', '/b.css' ),
			'encoded dots'            => array( '%2E%2e/b.css', '/a/c/page.html', '/a/b.css' ),
			'doubled slashes'         => array( 'b//c.css', '/a/', '/a/b/c.css' ),
			'trailing slash kept'     => array( '../b/', '/a/c/page.html', '/a/b/' ),
			'encoded names untouched' => array( 'my%20file.css', '/a/', '/a/my%20file.css' ),
			'base without a path'     => array( 'b.css', '/', '/b.css' ),
		);
	}

	/**
	 * Counts only files under the content and includes folders that are safe to copy.
	 */
	public function test_tells_files_from_routes(): void {
		$this->assertTrue( UrlParser::is_file_path( '/blog/wp-includes/blocks/cover/style.css' ) );
		$this->assertTrue( UrlParser::is_file_path( 'wp-content/uploads/guide.pdf' ) );
		$this->assertFalse( UrlParser::is_file_path( '/wp-content/plugins/x/download.php' ) );
		$this->assertFalse( UrlParser::is_file_path( '/notes.pdf' ) );
		$this->assertFalse( UrlParser::is_file_path( '/about/' ) );
	}
}
