<?php
/**
 * Tests which release is offered as an update and which of its files is used.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Staticberg\Source\GitHubReleases;

/**
 * Verifies that only higher plain version tags count, and that an unclear choice of file is not guessed.
 */
final class GitHubReleasesTest extends TestCase {
	/**
	 * Picks the highest version above the current one.
	 *
	 * @param string   $current  Tag in use.
	 * @param string[] $tags     Tags of the repository.
	 * @param string   $expected Tag to offer, or an empty string.
	 */
	#[DataProvider( 'tag_lists' )]
	public function test_newest_after( string $current, array $tags, string $expected ): void {
		$this->assertSame( $expected, GitHubReleases::newest_after( $current, $tags ) );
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

	/**
	 * Picks a file by name, or the only one, and never guesses between several.
	 *
	 * @param string[] $names     Files of the release.
	 * @param string[] $preferred Names to look for.
	 * @param string   $expected  Chosen file, or an empty string.
	 */
	#[DataProvider( 'asset_lists' )]
	public function test_choose_asset( array $names, array $preferred, string $expected ): void {
		$this->assertSame( $expected, GitHubReleases::choose_asset( $names, $preferred ) );
	}

	/**
	 * Provides release files.
	 *
	 * @return array<string, array{0: string[], 1: string[], 2: string}>
	 */
	public static function asset_lists(): array {
		return array(
			'only file'       => array( array( 'build.zip' ), array( 'a.zip' ), 'build.zip' ),
			'preferred order' => array( array( 'a.zip', 'b.zip' ), array( 'b.zip', 'a.zip' ), 'b.zip' ),
			'several'         => array( array( 'x.zip', 'y.zip' ), array( 'a.zip' ), '' ),
			'none'            => array( array(), array( 'a.zip' ), '' ),
		);
	}
}
