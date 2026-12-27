<?php
/**
 * Tests which tag is offered as a theme update.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Staticberg\Source\ThemeReleases;

/**
 * Verifies that only higher plain version tags count.
 */
final class ThemeReleasesTest extends TestCase {
	/**
	 * Picks the highest version above the current one.
	 *
	 * @param string   $current  Tag in use.
	 * @param string[] $tags     Tags of the repository.
	 * @param string   $expected Tag to offer, or an empty string.
	 */
	#[DataProvider( 'tag_lists' )]
	public function test_newest_after( string $current, array $tags, string $expected ): void {
		$this->assertSame( $expected, ThemeReleases::newest_after( $current, $tags ) );
	}

	/**
	 * Provides tag lists.
	 *
	 * @return array<string, array{0: string, 1: string[], 2: string}>
	 */
	public static function tag_lists(): array {
		return array(
			'numeric, not textual, order' => array( 'v1.9.0', array( 'v1.10.0', 'v1.9.1' ), 'v1.10.0' ),
			'nothing newer'               => array( 'v2.0', array( 'v1.0', 'v2.0' ), '' ),
			'same release, longer name'   => array( 'v1.2', array( 'v1.2.0' ), '' ),
			'mixed prefix'                => array( '1.4.8', array( 'v1.4.8', 'v1.5.0' ), 'v1.5.0' ),
			'pre-release ignored'         => array( 'v1.0.0', array( 'v1.1.0-rc1', 'v2.0.0-beta' ), '' ),
			'other names ignored'         => array( 'v1.0.0', array( 'theme/v2.0.0', 'latest' ), '' ),
			'current is not a version'    => array( 'stable', array( 'v2.0.0' ), '' ),
		);
	}
}
