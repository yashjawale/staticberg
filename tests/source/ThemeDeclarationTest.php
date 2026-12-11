<?php
/**
 * Tests theme declarations, which must be pinned and safe.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Staticberg\Source\SiteSettingsDocument;
use Staticberg\Source\SourceException;
use Staticberg\Source\ThemeDeclaration;

/**
 * Verifies the three theme sources parse, round-trip, and reject unpinned or unsafe values.
 */
final class ThemeDeclarationTest extends TestCase {
	/**
	 * Full commit SHA used by the Git declarations.
	 *
	 * @var string
	 */
	private const SHA = '0123456789abcdef0123456789abcdef01234567';

	/**
	 * Keeps each source's fields and derives its package URL.
	 */
	public function test_parses_each_source(): void {
		$cases = array(
			array(
				array(
					'source'  => 'wordpress.org',
					'slug'    => 'twentytwentyfive',
					'version' => '1.5',
				),
				'https://downloads.wordpress.org/theme/twentytwentyfive.1.5.zip',
			),
			array(
				array(
					'source'       => 'git',
					'slug'         => 'docs',
					'repository'   => 'https://github.com/example/docs-theme.git',
					'commit'       => self::SHA,
					'subdirectory' => 'themes/docs',
				),
				'https://codeload.github.com/example/docs-theme/zip/' . self::SHA,
			),
			array(
				array(
					'source' => 'local',
					'slug'   => 'My_Theme-2.0',
				),
				'',
			),
		);

		foreach ( $cases as list( $data, $url ) ) {
			$declaration = ThemeDeclaration::from_array( $data );
			$this->assertSame( $data, $declaration->to_array() );
			$this->assertSame( $url, $declaration->package_url() );
		}
	}

	/**
	 * Writes the declaration next to the site settings and reads it back; the key is optional.
	 */
	public function test_round_trips_through_site_json(): void {
		$declaration = ThemeDeclaration::from_array(
			array(
				'source' => 'local',
				'slug'   => 'mine',
			)
		);
		$json        = SiteSettingsDocument::serialize( array( 'title' => 'T' ), $declaration );

		$this->assertEquals( $declaration, SiteSettingsDocument::parse_theme( $json ) );
		$this->assertSame( array( 'title' => 'T' ), SiteSettingsDocument::parse( $json ) );
	}

	/**
	 * Rejects declarations that are unpinned, unsafe, or have fields from another source.
	 *
	 * @param array<string, mixed> $data   Declaration.
	 * @param string               $detail Text the message must contain.
	 */
	#[DataProvider( 'invalid_declarations' )]
	public function test_rejects_invalid_declarations( array $data, string $detail ): void {
		try {
			ThemeDeclaration::from_array( $data );
			$this->fail( 'Expected the declaration to be rejected.' );
		} catch ( SourceException $exception ) {
			$this->assertContains( $exception->get_error_code(), array( 'invalid_file', 'invalid_path' ) );
			$this->assertStringContainsString( $detail, $exception->getMessage() );
		}
	}

	/**
	 * Provides invalid declarations.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public static function invalid_declarations(): array {
		$org = static fn( string $version ): array => array(
			'source'  => 'wordpress.org',
			'slug'    => 'a',
			'version' => $version,
		);
		$git = static fn( array $fields ): array => $fields + array(
			'source'     => 'git',
			'slug'       => 'a',
			'repository' => 'https://github.com/o/r',
			'commit'     => self::SHA,
		);

		return array(
			'latest'             => array( $org( 'latest' ), 'exact release' ),
			'range'              => array( $org( '^1.0' ), 'exact release' ),
			'wildcard'           => array( $org( '1.x' ), 'exact release' ),
			'trailing newline'   => array( $org( "1.5\n" ), 'exact release' ),
			'branch'             => array( $git( array( 'commit' => 'main' ) ), 'git rev-parse' ),
			'tag'                => array( $git( array( 'commit' => 'v1.0.0' ) ), 'git rev-parse' ),
			'short SHA'          => array( $git( array( 'commit' => '0123456' ) ), 'git rev-parse' ),
			'other host'         => array( $git( array( 'repository' => 'https://example.com/o/r' ) ), 'GitHub URL' ),
			'credentials'        => array( $git( array( 'repository' => 'https://token@github.com/o/r' ) ), 'GitHub URL' ),
			'plain HTTP'         => array( $git( array( 'repository' => 'http://github.com/o/r' ) ), 'GitHub URL' ),
			'dot repository'     => array( $git( array( 'repository' => 'https://github.com/o/..' ) ), 'GitHub URL' ),
			'traversal'          => array( $git( array( 'subdirectory' => '../x' ) ), 'relative segment' ),
			'path as slug'       => array(
				array(
					'source' => 'local',
					'slug'   => '../evil',
				),
				'slug',
			),
			'hidden slug'        => array(
				array(
					'source' => 'local',
					'slug'   => '.hidden',
				),
				'slug',
			),
			'unknown source'     => array(
				array(
					'source' => 'svn',
					'slug'   => 'a',
				),
				'source',
			),
			'foreign field'      => array(
				array(
					'source'  => 'local',
					'slug'    => 'a',
					'version' => '1.0',
				),
				'version',
			),
			'missing the source' => array( array( 'slug' => 'a' ), 'source' ),
		);
	}
}
