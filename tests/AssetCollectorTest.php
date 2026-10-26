<?php
/**
 * Tests safe local asset path mapping.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\Assets\AssetCollector;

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
}
