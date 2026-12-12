<?php
/**
 * Tests safe local asset path mapping.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Staticberg\Build\AssetCollector;

/**
 * Verifies copied paths match rewritten URLs for WordPress subdirectory installs.
 */
final class AssetCollectorTest extends TestCase {
	/**
	 * Removes the WordPress installation prefix when mapping an asset to output.
	 */
	public function test_maps_subdirectory_install_assets_to_site_root(): void {
		$collector = AssetCollector::get_instance();
		$method    = ( new \ReflectionClass( $collector ) )->getMethod( 'get_safe_relative_path' );
		$path      = $method->invoke( $collector, array( 'path' => '/wordpress/wp-content/themes/example/style.css' ), array( 'path' => '/wordpress/' ) );

		$this->assertSame( 'wp-content/themes/example/style.css', $path );
	}

	/**
	 * Keeps the site's port on root-relative assets, so stylesheet and manifest references resolve on the same site.
	 */
	public function test_absolute_asset_urls_keep_the_site_port(): void {
		$collector = AssetCollector::get_instance();
		$method    = ( new \ReflectionClass( $collector ) )->getMethod( 'get_absolute_url' );
		$source    = array(
			'scheme' => 'http',
			'host'   => 'localhost',
			'port'   => 8888,
			'path'   => '/',
		);

		$this->assertSame(
			'http://localhost:8888/site.webmanifest?ver=1',
			$method->invoke(
				$collector,
				array(
					'path'  => '/site.webmanifest',
					'query' => 'ver=1',
				),
				$source
			)
		);
		$this->assertSame(
			'https://localhost:8888/style.css',
			$method->invoke(
				$collector,
				array(
					'scheme' => 'https',
					'host'   => 'localhost',
					'port'   => 8888,
					'path'   => '/style.css',
				),
				$source
			)
		);
	}

	/**
	 * Resolves references against the file that holds them, using browser path rules.
	 *
	 * @param string      $reference Reference as written.
	 * @param string|null $expected  Absolute URL, or null when the reference is not fetchable.
	 */
	#[DataProvider( 'reference_cases' )]
	public function test_resolves_references_against_the_containing_file( string $reference, ?string $expected ): void {
		$collector = AssetCollector::get_instance();
		$method    = ( new \ReflectionClass( $collector ) )->getMethod( 'resolve_reference_url' );

		$this->assertSame( $expected, $method->invoke( $collector, $reference, 'http://author.test/wp-content/themes/x/style.css' ) );
	}

	/**
	 * Lists references and what they resolve to.
	 *
	 * @return array<string, array{string, string|null}> Reference cases.
	 */
	public static function reference_cases(): array {
		return array(
			'sibling'              => array( 'img/a.png', 'http://author.test/wp-content/themes/x/img/a.png' ),
			'parent directory'     => array( '../fonts/f.woff2?v=1', 'http://author.test/wp-content/themes/fonts/f.woff2?v=1' ),
			'root relative'        => array( '/logo.png', 'http://author.test/logo.png' ),
			'scheme relative'      => array( '//cdn.test/a.css', 'http://cdn.test/a.css' ),
			'absolute'             => array( 'https://other.test/a.png', 'https://other.test/a.png' ),
			'fragment dropped'     => array( 'a.png#top', 'http://author.test/wp-content/themes/x/a.png' ),
			'encoded name kept'    => array( 'my%20file.png', 'http://author.test/wp-content/themes/x/my%20file.png' ),
			'above the root'       => array( '../../../../../a.png', 'http://author.test/a.png' ),
			'encoded dot segments' => array( '%2e%2e/a.png', 'http://author.test/wp-content/themes/a.png' ),
			'data url'             => array( 'data:image/png;base64,AAAA', null ),
			'fragment only'        => array( '#top', null ),
			'other scheme'         => array( 'ftp://files.test/a.png', null ),
			'query only'           => array( '?v=2', null ),
		);
	}
}
