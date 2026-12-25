<?php
/**
 * Tests which addresses a site can be built for.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Staticberg\Build\BackgroundBuild;

/**
 * Holds the server to the cases the admin form's test names, so the two checks stay alike.
 */
final class DestinationTest extends TestCase {
	/**
	 * Lists addresses with whether they are usable.
	 *
	 * @return array<string, array{0: string, 1: bool}> Address and expected answer.
	 */
	public static function addresses(): array {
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

	/**
	 * Accepts plain http and https addresses only.
	 *
	 * @param string $url      Address.
	 * @param bool   $expected Whether it is usable.
	 */
	#[DataProvider( 'addresses' )]
	public function test_destination( string $url, bool $expected ): void {
		$this->assertSame( $expected, BackgroundBuild::is_destination( $url ) );
	}
}
