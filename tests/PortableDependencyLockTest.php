<?php
/**
 * Tests strict portable dependency lock validation and serialization.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Staticberg\PortableSource\PortableDependencyLock;

/**
 * Verifies exact dependency resolution records without bootstrapping WordPress.
 */
final class PortableDependencyLockTest extends TestCase {
	/**
	 * Validates required runtime versions and deterministically sorts plugins.
	 */
	public function test_normalizes_exact_versions_and_plugin_order(): void {
		$lock      = array(
			'formatVersion'     => 1,
			'wordpressVersion'  => '6.8.3',
			'phpVersion'        => '8.4.13',
			'staticbergVersion' => '1.2.0',
			'buildEnvironment'  => 'staticberg/wp-build:2026.10.1',
			'theme'             => array(
				'slug'    => 'example-theme',
				'version' => '2.3.1',
				'commit'  => 'ABCDEF1234567',
			),
			'plugins'           => array(
				array(
					'slug'    => 'z-plugin',
					'version' => '1.0.0',
				),
				array(
					'slug'    => 'a-plugin',
					'version' => '3.4.5',
				),
			),
		);
		$document  = new PortableDependencyLock();
		$validated = $document->validate( $lock );

		$this->assertSame( array( 'a-plugin', 'z-plugin' ), array_column( $validated['plugins'], 'slug' ) );
		$this->assertSame( strtolower( $lock['theme']['commit'] ), $validated['theme']['commit'] );
		$this->assertSame( $validated, $document->validate( json_decode( $document->serialize( $lock ), true, 512, JSON_THROW_ON_ERROR ) ) );
	}

	/**
	 * Rejects version ranges and duplicate plugin entries.
	 *
	 * @dataProvider invalid_locks
	 * @param array<string, mixed> $lock Invalid dependency lock document.
	 */
	#[DataProvider( 'invalid_locks' )]
	public function test_rejects_inexact_or_ambiguous_lock_data( array $lock ): void {
		$this->expectException( \InvalidArgumentException::class );
		( new PortableDependencyLock() )->validate( $lock );
	}

	/**
	 * Supplies invalid lock examples.
	 *
	 * @return array<string, array{array<string, mixed>}> Invalid locks.
	 */
	public static function invalid_locks(): array {
		$valid = array(
			'formatVersion'     => 1,
			'wordpressVersion'  => '6.8.3',
			'phpVersion'        => '8.4.13',
			'staticbergVersion' => '1.2.0',
			'buildEnvironment'  => 'staticberg/wp-build:2026.10.1',
		);
		return array(
			'version range'     => array( array_merge( $valid, array( 'phpVersion' => '^8.4' ) ) ),
			'duplicate plugins' => array(
				array_merge(
					$valid,
					array(
						'plugins' => array(
							array(
								'slug'    => 'example',
								'version' => '1.0',
							),
							array(
								'slug'    => 'example',
								'version' => '1.1',
							),
						),
					)
				),
			),
		);
	}

	/**
	 * Keeps the checked-in JSON Schema synchronized with the lock validator keys.
	 */
	public function test_schema_matches_supported_lock_keys(): void {
		$schema_json = file_get_contents( dirname( __DIR__ ) . '/schemas/dependencies.lock.schema.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the local checked-in schema, not a remote URL.
		$schema      = json_decode( $schema_json, true, 512, JSON_THROW_ON_ERROR );
		$this->assertSame( array( 'formatVersion', 'wordpressVersion', 'phpVersion', 'staticbergVersion', 'buildEnvironment' ), $schema['required'] );
		$this->assertSame( array( 'formatVersion', 'wordpressVersion', 'phpVersion', 'staticbergVersion', 'buildEnvironment', 'theme', 'plugins' ), array_keys( $schema['properties'] ) );
	}
}
