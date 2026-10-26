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
}
