<?php
/**
 * Tests safe local asset path mapping.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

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
}
