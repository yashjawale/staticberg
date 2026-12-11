<?php
/**
 * Tests the shared URL parser in standalone contexts.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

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
}
