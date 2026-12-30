<?php
/**
 * Tests plugin declarations, which must be pinned and safe.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Staticberg\Source\PluginDeclaration;
use Staticberg\Source\SourceException;

/**
 * Verifies what differs from {@see ThemeDeclarationTest}; both share the rules for versions and GitHub releases.
 */
final class PluginDeclarationTest extends TestCase {
	/**
	 * Keeps each source's fields and derives its package URL.
	 */
	public function test_parses_each_source(): void {
		$github = array(
			'source'     => 'github',
			'slug'       => 'blocks',
			'repository' => 'https://github.com/example/blocks',
			'release'    => 'v1.2',
			'asset'      => 'blocks.zip',
			'sha256'     => str_repeat( 'ab', 32 ),
		);

		$this->assertSame( 'https://downloads.wordpress.org/plugin/a.1.5.zip', PluginDeclaration::from_array( self::org( 'a' ) )->package_url() );
		$this->assertSame( self::org( 'a' ), PluginDeclaration::from_array( self::org( 'a' ) )->to_array() );
		$this->assertSame( 'https://github.com/example/blocks/releases/download/v1.2/blocks.zip', PluginDeclaration::from_array( $github )->package_url() );
		$this->assertSame( $github, PluginDeclaration::from_array( $github )->to_array() );
	}

	/**
	 * Rejects declarations that a rebuild could not install.
	 *
	 * @param array<string, string> $data   Declaration.
	 * @param string                $detail Text the message must contain.
	 */
	#[DataProvider( 'invalid_declarations' )]
	public function test_rejects_invalid_declarations( array $data, string $detail ): void {
		$this->expectException( SourceException::class );
		$this->expectExceptionMessage( $detail );

		PluginDeclaration::from_array( $data );
	}

	/**
	 * Provides invalid declarations.
	 *
	 * @return array<string, array{0: array<string, string>, 1: string}>
	 */
	public static function invalid_declarations(): array {
		return array(
			'range'      => array( self::org( 'a', '1.x' ), 'exact release' ),
			'path'       => array( self::org( '../a' ), 'A plugin "slug"' ),
			'Staticberg' => array( self::org( 'Staticberg' ), 'not Staticberg itself' ),
			'local'      => array(
				array(
					'source' => 'local',
					'slug'   => 'a',
				),
				'A plugin "source"',
			),
		);
	}

	/**
	 * Sorts a list by slug, and refuses two entries that share a directory.
	 */
	public function test_reads_a_list(): void {
		$this->assertSame( array( 'a', 'B' ), array_column( PluginDeclaration::list_from_array( array( self::org( 'B' ), self::org( 'a' ) ) ), 'slug' ) );

		$this->expectException( SourceException::class );
		$this->expectExceptionMessage( 'declared twice' );
		PluginDeclaration::list_from_array( array( self::org( 'a' ), self::org( 'A' ) ) );
	}

	/**
	 * Makes a WordPress.org declaration.
	 *
	 * @param string $slug    Plugin directory.
	 * @param string $version Version.
	 * @return array<string, string> Declaration.
	 */
	private static function org( string $slug, string $version = '1.5' ): array {
		return array(
			'source'  => 'wordpress.org',
			'slug'    => $slug,
			'version' => $version,
		);
	}
}
