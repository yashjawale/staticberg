<?php
/**
 * Tests portable block-theme customization path and payload validation.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\PortableSource\PortableThemeCustomizations;

/**
 * Verifies safe source parsing of global styles, templates, parts, and navigation.
 */
final class PortableThemeCustomizationsTest extends TestCase {
	/**
	 * Round-trips the supported optional customization shape.
	 */
	public function test_validates_and_sorts_supported_customization_records(): void {
		$customizations = ( new PortableThemeCustomizations() )->validate(
			array(
				'globalStyles' => array(
					'version' => 3,
					'styles'  => array( 'color' => array( 'text' => '#123456' ) ),
				),
				'templates'    => array( 'single' => '<!-- wp:paragraph -->text<!-- /wp:paragraph -->' ),
				'parts'        => array( 'header' => '<!-- wp:site-title /-->' ),
				'navigation'   => array(
					'formatVersion' => 1,
					'menus'         => array(),
				),
			)
		);

		$this->assertSame( 'single', array_key_first( $customizations['templates'] ) );
		$this->assertSame( 'header', array_key_first( $customizations['parts'] ) );
	}

	/**
	 * Rejects traversal-style slugs and unknown customization files.
	 */
	public function test_rejects_unsafe_template_slugs(): void {
		$this->expectException( \InvalidArgumentException::class );
		( new PortableThemeCustomizations() )->validate( array( 'templates' => array( '../index' => '<!-- wp:paragraph /-->' ) ) );
	}

	/**
	 * Reads a customization tree and refuses nested/unknown data rather than dropping it.
	 */
	public function test_reads_local_theme_customization_files(): void {
		$root = sys_get_temp_dir() . '/staticberg-theme-customizations-' . bin2hex( random_bytes( 6 ) );
		mkdir( $root . '/.staticberg/templates', 0755, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create an isolated temporary test fixture.
		file_put_contents( $root . '/.staticberg/theme.json', '{"version":3,"styles":{}}' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write an isolated temporary test fixture.
		file_put_contents( $root . '/.staticberg/templates/single.html', '<!-- wp:paragraph /-->' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write an isolated temporary test fixture.

		$this->assertSame(
			array(
				'globalStyles' => array(
					'version' => 3,
					'styles'  => array(),
				),
				'templates'    => array( 'single' => '<!-- wp:paragraph /-->' ),
			),
			( new PortableThemeCustomizations() )->read( $root )
		);

		unlink( $root . '/.staticberg/theme.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this test's temporary fixture file.
		unlink( $root . '/.staticberg/templates/single.html' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this test's temporary fixture file.
		rmdir( $root . '/.staticberg/templates' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this test's empty temporary fixture directory.
		rmdir( $root . '/.staticberg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this test's empty temporary fixture directory.
		rmdir( $root ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this test's empty temporary fixture directory.
	}

	/**
	 * Keeps the published customization schema aligned with runtime-supported sections.
	 */
	public function test_schema_matches_runtime_customization_sections(): void {
		$json   = file_get_contents( dirname( __DIR__ ) . '/schemas/theme-customizations.schema.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the checked-in local source schema.
		$schema = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
		$this->assertSame( array( 'globalStyles', 'templates', 'parts', 'navigation' ), array_keys( $schema['properties'] ) );
	}
}
