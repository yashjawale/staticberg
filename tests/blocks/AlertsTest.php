<?php
/**
 * Tests of the alerts' styles.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Staticberg\Alerts;

/**
 * Checks how WordPress's icons become masks.
 */
final class AlertsTest extends TestCase {
	/**
	 * An icon of each way WordPress has drawn them, and the line width expected of it.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function icons(): array {
		return array(
			'filled, as in WordPress 7.1'   => array( '<svg xmlns="http://www.w3.org/2000/svg" viewbox="0 0 24 24"><path d="M4 4h16v16H4z" /></svg>', '0.55' ),
			'outlined, as in WordPress 7.2' => array( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" style="fill: none" stroke="currentColor" stroke-width="1.5"><path d="M4 4h16v16H4z" stroke-linejoin="round" /></svg>', '2.05' ),
		);
	}

	/**
	 * A browser shows nothing for an SVG that is not valid XML, such as one with an attribute twice.
	 *
	 * @param string $svg   Icon from WordPress.
	 * @param string $width Expected line width.
	 */
	#[DataProvider( 'icons' )]
	public function test_an_icon_stays_valid_and_gets_a_heavier_line( string $svg, string $width ): void {
		$root = simplexml_load_string( Alerts::mask_icon( $svg ) );

		self::assertNotFalse( $root );
		self::assertSame( 'black', (string) $root['stroke'] );
		self::assertSame( $width, (string) $root['stroke-width'] );
		self::assertSame( '0 0 24 24', (string) $root['viewBox'] );
	}
}
