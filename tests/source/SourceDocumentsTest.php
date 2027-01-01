<?php
/**
 * Tests the taxonomy and site settings documents.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Staticberg\Source\SiteSettingsDocument;
use Staticberg\Source\SourceException;
use Staticberg\Source\TaxonomiesDocument;
use Staticberg\Source\ThemeDeclaration;

/**
 * Verifies the small JSON documents accept valid input, normalize it, and reject bad input by file.
 */
final class SourceDocumentsTest extends TestCase {
	/**
	 * Round-trips terms; serialization omits empty values and sorts by slug.
	 */
	public function test_taxonomies_round_trip(): void {
		$json = '{"formatVersion":1,"categories":[{"slug":"a","name":"A","description":"","parent":""},{"slug":"b","name":"B","description":"","parent":"a"}],"tags":[]}';

		$parsed = TaxonomiesDocument::parse( $json );
		$again  = TaxonomiesDocument::parse( TaxonomiesDocument::serialize( $parsed['categories'], $parsed['tags'] ) );

		$this->assertSame( $parsed, $again );
		$this->assertStringNotContainsString( '"description"', TaxonomiesDocument::serialize( $parsed['categories'], $parsed['tags'] ) );

		$reversed = TaxonomiesDocument::serialize( array_reverse( $parsed['categories'] ), array() );
		$this->assertLessThan( strpos( $reversed, '"b"' ), strpos( $reversed, '"a"' ) );
	}

	/**
	 * Keeps the terms of custom taxonomies, with their parents, apart from categories and tags.
	 */
	public function test_custom_taxonomies_round_trip(): void {
		$genres = array(
			array(
				'slug'        => 'space',
				'name'        => 'Space',
				'description' => '',
				'parent'      => 'sci-fi',
			),
			array(
				'slug'        => 'sci-fi',
				'name'        => 'Sci-fi',
				'description' => 'Far out',
				'parent'      => '',
			),
		);
		$json   = TaxonomiesDocument::serialize(
			array(),
			array(),
			array(
				'genre' => $genres,
				'mood'  => array(),
			)
		);
		$parsed = TaxonomiesDocument::parse( $json );

		$this->assertSame( array( 'genre' ), array_keys( $parsed['taxonomies'] ) );
		$this->assertSame( array_reverse( $genres ), $parsed['taxonomies']['genre'] );
		$this->assertSame( $json, TaxonomiesDocument::serialize( $parsed['categories'], $parsed['tags'], $parsed['taxonomies'] ) );
	}

	/**
	 * Rejects term files that cannot be imported safely.
	 *
	 * @param string $json  File contents.
	 * @param string $code  Expected error code.
	 */
	#[DataProvider( 'bad_taxonomies' )]
	public function test_taxonomies_reject_bad_input( string $json, string $code ): void {
		try {
			TaxonomiesDocument::parse( $json );
			$this->fail( 'Expected the file to be rejected.' );
		} catch ( SourceException $exception ) {
			$this->assertSame( $code, $exception->get_error_code() );
			$this->assertSame( TaxonomiesDocument::PATH, $exception->get_source_path() );
		}
	}

	/**
	 * Supplies invalid taxonomy files.
	 *
	 * @return array<string, array{string, string}> JSON and expected error code.
	 */
	public static function bad_taxonomies(): array {
		return array(
			'wrong version'  => array( '{"formatVersion":2,"categories":[]}', 'invalid_file' ),
			'duplicate slug' => array( '{"formatVersion":1,"categories":[{"slug":"a","name":"A"},{"slug":"a","name":"B"}]}', 'invalid_file' ),
			'unknown parent' => array( '{"formatVersion":1,"categories":[{"slug":"a","name":"A","parent":"zzz"}]}', 'missing_reference' ),
			'parent cycle'   => array( '{"formatVersion":1,"categories":[{"slug":"a","name":"A","parent":"b"},{"slug":"b","name":"B","parent":"a"}]}', 'invalid_file' ),
			'unknown key'    => array( '{"formatVersion":1,"categories":[],"menus":[]}', 'invalid_file' ),
		);
	}

	/**
	 * Parses valid settings, including a homepage that shows a page.
	 */
	public function test_settings_parse(): void {
		$settings = SiteSettingsDocument::parse( '{"formatVersion":1,"site":{"title":"T","postsPerPage":5,"permalinks":{"structure":"/%postname%/"},"homepage":{"show":"page","page":"home"}}}' );

		$this->assertSame( 'T', $settings['title'] );
		$this->assertSame( 5, $settings['postsPerPage'] );
		$this->assertSame( 'home', $settings['homepage']['page'] );
	}

	/**
	 * Rejects settings WordPress would silently misinterpret.
	 *
	 * @param string $site The `site` object as JSON.
	 */
	#[DataProvider( 'bad_settings' )]
	public function test_settings_reject_bad_input( string $site ): void {
		try {
			SiteSettingsDocument::parse( '{"formatVersion":1,"site":' . $site . '}' );
			$this->fail( 'Expected the file to be rejected.' );
		} catch ( SourceException $exception ) {
			$this->assertSame( 'invalid_file', $exception->get_error_code() );
			$this->assertSame( SiteSettingsDocument::PATH, $exception->get_source_path() );
		}
	}

	/**
	 * Supplies invalid `site` objects.
	 *
	 * @return array<string, array{string}> The `site` JSON.
	 */
	public static function bad_settings(): array {
		return array(
			'zero posts per page'        => array( '{"postsPerPage":0}' ),
			'relative permalink'         => array( '{"permalinks":{"structure":"%postname%"}}' ),
			'bad timezone'               => array( '{"timezone":"Mars/Base"}' ),
			'bad homepage mode'          => array( '{"homepage":{"show":"nothing"}}' ),
			'page without page homepage' => array( '{"homepage":{"show":"posts","page":"home"}}' ),
			'unknown setting'            => array( '{"theme":"x"}' ),
		);
	}

	/**
	 * Keeps the address a source is published at when the file is written and read again, and leaves it out when there is none.
	 */
	public function test_destination_round_trips(): void {
		$theme = ThemeDeclaration::from_array(
			array(
				'source'  => 'wordpress.org',
				'slug'    => 'twentytwentyfive',
				'version' => '1.5',
			)
		);
		$json  = SiteSettingsDocument::serialize( array( 'title' => 'T' ), $theme, array(), 'https://owner.github.io/project/' );

		$this->assertSame( 'https://owner.github.io/project/', SiteSettingsDocument::parse_destination( $json ) );
		// The other readers accept the file, so a source with an address still imports.
		$this->assertSame( array( 'title' => 'T' ), SiteSettingsDocument::parse( $json ) );
		$this->assertEquals( $theme, SiteSettingsDocument::parse_theme( $json ) );

		$without = SiteSettingsDocument::serialize( array( 'title' => 'T' ), $theme );
		$this->assertStringNotContainsString( 'destination', $without );
		$this->assertSame( '', SiteSettingsDocument::parse_destination( $without ) );
	}

	/**
	 * Records search only when it is on, and accepts nothing but true or false.
	 */
	public function test_search_round_trips(): void {
		$theme = ThemeDeclaration::from_array(
			array(
				'source'  => 'wordpress.org',
				'slug'    => 'twentytwentyfive',
				'version' => '1.5',
			)
		);
		$json  = SiteSettingsDocument::serialize( array( 'title' => 'T' ), $theme, array(), '', true );

		$this->assertTrue( SiteSettingsDocument::parse_search( $json ) );
		$this->assertSame( array( 'title' => 'T' ), SiteSettingsDocument::parse( $json ) );

		$without = SiteSettingsDocument::serialize( array( 'title' => 'T' ), $theme );
		$this->assertStringNotContainsString( 'search', $without );
		$this->assertFalse( SiteSettingsDocument::parse_search( $without ) );

		$this->expectException( SourceException::class );
		SiteSettingsDocument::parse_search( '{"formatVersion":1,"search":"yes"}' );
	}

	/**
	 * Rejects an address a build or the dashboard would refuse, so a source never holds one.
	 *
	 * @param string $value The `destination` value as JSON.
	 */
	#[DataProvider( 'bad_destinations' )]
	public function test_destination_rejects_bad_input( string $value ): void {
		try {
			SiteSettingsDocument::parse_destination( '{"formatVersion":1,"destination":' . $value . '}' );
			$this->fail( 'Expected the file to be rejected.' );
		} catch ( SourceException $exception ) {
			$this->assertSame( 'invalid_file', $exception->get_error_code() );
			$this->assertSame( SiteSettingsDocument::PATH, $exception->get_source_path() );
		}
	}

	/**
	 * Supplies invalid `destination` values.
	 *
	 * @return array<string, array{string}> The value as JSON.
	 */
	public static function bad_destinations(): array {
		return array(
			'not text'    => array( '5' ),
			'empty'       => array( '""' ),
			'no scheme'   => array( '"example.com/blog/"' ),
			'not http'    => array( '"ftp://example.com/"' ),
			'credentials' => array( '"https://user:pass@example.com/"' ),
			'query'       => array( '"https://example.com/?a=1"' ),
			'fragment'    => array( '"https://example.com/#top"' ),
			'space'       => array( '"https://example.com/my site/"' ),
		);
	}
}
