<?php
/**
 * Tests initial portable source metadata validation.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Staticberg\PortableSource\PortableSourceValidator;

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
						'source_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
						'title'     => 'Example documentation',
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
	 * Rejects non-GitHub Git repositories now that the supported Git host is explicit.
	 */
	public function test_rejects_unsupported_git_hosts(): void {
		$configuration = array(
			'formatVersion' => 1,
			'site'          => array(
				'source_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
				'title'     => 'Example',
				'language'  => 'en-US',
				'timezone'  => 'UTC',
			),
			'theme'         => array(
				'repository' => 'https://gitlab.com/example/theme',
				'ref'        => 'main',
			),
		);
		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'github.com' );
		( new PortableSourceValidator() )->validate_site_configuration( $configuration );
	}

	/**
	 * Validates the checked-in source tree and its local block theme.
	 */
	public function test_validates_the_portable_source_fixture(): void {
		$source_path   = dirname( __DIR__ ) . '/fixtures/source';
		$configuration = ( new PortableSourceValidator() )->validate_directory( $source_path );

		$this->assertSame( 'themes/reference-theme', $configuration['theme']['path'] );
	}

	/**
	 * Keeps the runtime validator's accepted keys synchronized with the JSON Schema.
	 */
	public function test_schema_keys_match_the_supported_runtime_contract(): void {
		$schema_path = dirname( __DIR__ ) . '/schemas/site.schema.json';
		$schema_json = file_get_contents( $schema_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the local checked-in schema fixture; no remote URL is requested.
		$schema      = json_decode( $schema_json, true, 512, JSON_THROW_ON_ERROR );

		$this->assertSame( 'https://json-schema.org/draft/2020-12/schema', $schema['$schema'] );
		$this->assertSame( array( 'formatVersion', 'site', 'theme' ), array_keys( $schema['properties'] ) );
		$this->assertSame( array( 'source_id', 'title', 'language', 'timezone', 'tagline', 'logoMediaId', 'iconMediaId', 'settings' ), array_keys( $schema['properties']['site']['properties'] ) );
		$this->assertSame( array( 'permalinkStructure', 'showOnFront', 'frontPageId', 'postsPageId', 'postsPerPage' ), array_keys( $schema['properties']['site']['properties']['settings']['properties'] ) );
		$this->assertSame( array( 'repository', 'ref', 'subdirectory', 'slug', 'path' ), array_keys( $schema['properties']['theme']['properties'] ) );
		$this->assertCount( 3, $schema['properties']['theme']['oneOf'] );
	}

	/**
	 * Accepts only the documented portable routing and pagination setting shapes.
	 */
	public function test_accepts_portable_site_settings(): void {
		$configuration = array(
			'formatVersion' => 1,
			'site'          => array(
				'source_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
				'title'     => 'Example',
				'language'  => 'en-US',
				'timezone'  => 'UTC',
				'tagline'   => 'Portable docs',
				'settings'  => array(
					'permalinkStructure' => '/%postname%/',
					'showOnFront'        => 'page',
					'frontPageId'        => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
					'postsPageId'        => 'cccccccc-cccc-4ccc-8ccc-cccccccccccc',
					'postsPerPage'       => 12,
				),
			),
			'theme'         => array( 'slug' => 'twentytwentyfive' ),
		);

		$this->assertNull( ( new PortableSourceValidator() )->validate_site_configuration( $configuration ) );
	}

	/**
	 * Rejects an invalid static front-page mode before source use.
	 */
	public function test_rejects_invalid_site_routing_setting(): void {
		$configuration = array(
			'formatVersion' => 1,
			'site'          => array(
				'source_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
				'title'     => 'Example',
				'language'  => 'en-US',
				'timezone'  => 'UTC',
				'settings'  => array( 'showOnFront' => 'attachment' ),
			),
			'theme'         => array( 'slug' => 'twentytwentyfive' ),
		);

		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'site.settings.showOnFront' );
		( new PortableSourceValidator() )->validate_site_configuration( $configuration );
	}

	/**
	 * Rejects unsupported keys instead of allowing an import to discard data silently.
	 */
	public function test_rejects_unknown_configuration_keys(): void {
		$configuration = array(
			'formatVersion' => 1,
			'site'          => array(
				'source_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
				'title'     => 'Example',
				'language'  => 'en-US',
				'timezone'  => 'UTC',
			),
			'theme'         => array(
				'repository' => 'https://github.com/example/theme',
				'ref'        => 'v1',
			),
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
			'site'          => array( 'source_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa' ),
			'theme'         => array(),
		);

		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'formatVersion 1' );
		( new PortableSourceValidator() )->validate_site_configuration( $configuration );
	}

	/**
	 * Requires source identity to be a stable UUID version 4 value.
	 */
	public function test_rejects_invalid_source_identity(): void {
		$configuration = array(
			'formatVersion' => 1,
			'site'          => array(
				'source_id' => 'wordpress-database-id',
				'title'     => 'Example',
				'language'  => 'en-US',
				'timezone'  => 'UTC',
			),
			'theme'         => array( 'slug' => 'twentytwentyfive' ),
		);

		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'site.source_id must be a stable UUID version 4' );
		( new PortableSourceValidator() )->validate_site_configuration( $configuration );
	}

	/**
	 * Accepts a theme requested by its WordPress.org directory slug.
	 */
	public function test_accepts_a_wordpress_org_theme_slug(): void {
		$configuration = array(
			'formatVersion' => 1,
			'site'          => array(
				'source_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
				'title'     => 'Example',
				'language'  => 'en-US',
				'timezone'  => 'UTC',
			),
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
			'site'          => array(
				'source_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
				'title'     => 'Example',
				'language'  => 'en-US',
				'timezone'  => 'UTC',
			),
			'theme'         => array( 'path' => 'themes/custom-theme' ),
		);

		$this->assertNull( ( new PortableSourceValidator() )->validate_site_configuration( $configuration ) );
	}

	/**
	 * Rejects ambiguous or malformed theme requests.
	 *
	 * @param array<string, mixed> $theme Invalid theme declaration.
	 */
	#[DataProvider( 'invalid_theme_configurations' )]
	public function test_rejects_invalid_theme_declarations( array $theme ): void {
		$configuration = array(
			'formatVersion' => 1,
			'site'          => array(
				'source_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
				'title'     => 'Example',
				'language'  => 'en-US',
				'timezone'  => 'UTC',
			),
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
			'repository and slug'    => array(
				'theme' => array(
					'repository' => 'https://github.com/example/theme',
					'ref'        => 'v1',
					'slug'       => 'theme',
				),
			),
			'subdirectory with slug' => array(
				'theme' => array(
					'slug'         => 'theme',
					'subdirectory' => 'theme',
				),
			),
			'absolute path'          => array( 'theme' => array( 'path' => '/themes/theme' ) ),
			'parent traversal'       => array( 'theme' => array( 'path' => 'themes/../theme' ) ),
			'backslash path'         => array( 'theme' => array( 'path' => 'themes\\theme' ) ),
			'path and slug'          => array(
				'theme' => array(
					'path' => 'themes/theme',
					'slug' => 'theme',
				),
			),
			'path and repository'    => array(
				'theme' => array(
					'path'       => 'themes/theme',
					'repository' => 'https://github.com/example/theme',
					'ref'        => 'v1',
				),
			),
			'windows drive path'     => array( 'theme' => array( 'path' => 'C:/themes/theme' ) ),
		);
	}
}
