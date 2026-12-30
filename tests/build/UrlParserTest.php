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

	/**
	 * Accepts only addresses a site can be published at.
	 *
	 * @param string $url      Address.
	 * @param bool   $expected Whether it is accepted.
	 */
	#[DataProvider( 'destinations' )]
	public function test_destination( string $url, bool $expected ): void {
		$this->assertSame( $expected, UrlParser::is_destination( $url ) );
	}

	/**
	 * Lists addresses and whether each is accepted.
	 *
	 * @return array<string, array{string, bool}> Address cases.
	 */
	public static function destinations(): array {
		return array(
			'folder'       => array( 'https://example.com/blog/', true ),
			'at sign path' => array( 'https://example.com/a@b/', true ),
			'space'        => array( 'https://example.com/a b', false ),
			'other scheme' => array( 'ftp://example.com', false ),
			'no slashes'   => array( 'https:example.com', false ),
			'no host'      => array( 'https://', false ),
			'credentials'  => array( 'https://user:pass@example.com/', false ),
			'empty user'   => array( 'https://@example.com/', false ),
			'query'        => array( 'https://example.com/blog/?a=1', false ),
			'empty query'  => array( 'https://example.com/blog/?', false ),
			'fragment'     => array( 'https://example.com/blog/#top', false ),
		);
	}
}
