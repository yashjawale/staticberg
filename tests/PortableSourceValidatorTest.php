<?php
/**
 * Tests initial portable source metadata validation.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\PortableSourceValidator;

/**
 * Verifies supported source metadata is accepted and unsafe ambiguity rejected.
 */
final class PortableSourceValidatorTest extends TestCase {
	/**
	 * Accepts the documented minimal source configuration.
	 */
	public function test_accepts_the_minimal_version_one_configuration(): void {
		$validator = new PortableSourceValidator();
		$this->assertNull(
			$validator->validate_site_configuration(
				array(
					'formatVersion' => 1,
					'site'          => array(
						'title'    => 'Example documentation',
						'language'  => 'en-US',
						'timezone'  => 'UTC',
					),
					'theme'         => array(
						'repository' => 'https://github.com/example/theme',
						'ref'        => '0123456789abcdef0123456789abcdef01234567',
					),
				)
			)
		);
	}

	/**
	 * Keeps the checked-in example source valid under the PHP import validator.
	 */
	public function test_validates_the_portable_source_fixture(): void {
		$fixture_path = dirname( __DIR__ ) . '/fixtures/source/.staticberg/site.json';
		$configuration = json_decode( file_get_contents( $fixture_path ), true, 512, JSON_THROW_ON_ERROR );

		$this->assertNull( ( new PortableSourceValidator() )->validate_site_configuration( $configuration ) );
	}

	/**
	 * Keeps the runtime validator's accepted keys synchronized with the JSON Schema.
	 */
	public function test_schema_keys_match_the_supported_runtime_contract(): void {
		$schema_path = dirname( __DIR__ ) . '/schemas/site.schema.json';
		$schema = json_decode( file_get_contents( $schema_path ), true, 512, JSON_THROW_ON_ERROR );

		$this->assertSame( 'https://json-schema.org/draft/2020-12/schema', $schema['$schema'] );
		$this->assertSame( array( 'formatVersion', 'site', 'theme' ), array_keys( $schema['properties'] ) );
		$this->assertSame( array( 'title', 'language', 'timezone' ), array_keys( $schema['properties']['site']['properties'] ) );
		$this->assertSame( array( 'repository', 'ref', 'subdirectory', 'slug', 'path' ), array_keys( $schema['properties']['theme']['properties'] ) );
		$this->assertCount( 3, $schema['properties']['theme']['oneOf'] );
	}

	/**
	 * Rejects unsupported keys instead of allowing an import to discard data silently.
	 */
	public function test_rejects_unknown_configuration_keys(): void {
		$configuration = array(
			'formatVersion' => 1,
			'site'          => array( 'title' => 'Example', 'language' => 'en-US', 'timezone' => 'UTC' ),
			'theme'         => array( 'repository' => 'https://github.com/example/theme', 'ref' => 'v1' ),
			'credentials'   => array( 'token' => 'must-not-be-portable' ),
		);

		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'unsupported key "credentials"' );
		( new PortableSourceValidator() )->validate_site_configuration( $configuration );
	}

	/**
	 * Rejects unsupported schema versions before interpreting their fields.
	 */
	public function test_rejects_unknown_format_versions(): void {
		$configuration = array(
			'formatVersion' => 2,
			'site'          => array(),
			'theme'         => array(),
		);

		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'formatVersion 1' );
		( new PortableSourceValidator() )->validate_site_configuration( $configuration );
	}

	/**
	 * Accepts a theme requested by its WordPress.org directory slug.
	 */
	public function test_accepts_a_wordpress_org_theme_slug(): void {
		$configuration = array(
			'formatVersion' => 1,
			'site'          => array( 'title' => 'Example', 'language' => 'en-US', 'timezone' => 'UTC' ),
			'theme'         => array( 'slug' => 'twentytwentyfive' ),
		);

		$this->assertNull( ( new PortableSourceValidator() )->validate_site_configuration( $configuration ) );
	}

	/**
	 * Accepts a theme directory included relative to the portable source root.
	 */
	public function test_accepts_a_relative_theme_directory(): void {
		$configuration = array(
			'formatVersion' => 1,
			'site'          => array( 'title' => 'Example', 'language' => 'en-US', 'timezone' => 'UTC' ),
			'theme'         => array( 'path' => 'themes/custom-theme' ),
		);

		$this->assertNull( ( new PortableSourceValidator() )->validate_site_configuration( $configuration ) );
	}

	/**
	 * Rejects ambiguous or malformed WordPress.org theme requests.
	 *
	 * @dataProvider invalid_theme_configurations
	 * @param array<string, mixed> $theme Invalid theme declaration.
	 */
	public function test_rejects_invalid_theme_declarations( array $theme ): void {
		$configuration = array(
			'formatVersion' => 1,
			'site'          => array( 'title' => 'Example', 'language' => 'en-US', 'timezone' => 'UTC' ),
			'theme'         => $theme,
		);

		$this->expectException( \InvalidArgumentException::class );
		( new PortableSourceValidator() )->validate_site_configuration( $configuration );
	}

	/**
	 * Supplies malformed or mutually exclusive theme declarations.
	 *
	 * @return array<string, array{theme: array<string, mixed>}> Invalid theme configurations.
	 */
	public static function invalid_theme_configurations(): array {
		return array(
			'empty'                  => array( 'theme' => array() ),
			'bad slug'               => array( 'theme' => array( 'slug' => '../theme' ) ),
			'repository and slug'    => array( 'theme' => array( 'repository' => 'https://github.com/example/theme', 'ref' => 'v1', 'slug' => 'theme' ) ),
			'subdirectory with slug' => array( 'theme' => array( 'slug' => 'theme', 'subdirectory' => 'theme' ) ),
			'absolute path'          => array( 'theme' => array( 'path' => '/themes/theme' ) ),
			'parent traversal'       => array( 'theme' => array( 'path' => 'themes/../theme' ) ),
			'backslash path'         => array( 'theme' => array( 'path' => 'themes\\theme' ) ),
			'path and slug'          => array( 'theme' => array( 'path' => 'themes/theme', 'slug' => 'theme' ) ),
			'path and repository'    => array( 'theme' => array( 'path' => 'themes/theme', 'repository' => 'https://github.com/example/theme', 'ref' => 'v1' ) ),
			'windows drive path'     => array( 'theme' => array( 'path' => 'C:/themes/theme' ) ),
		);
	}
}
