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
}
