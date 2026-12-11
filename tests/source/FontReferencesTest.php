<?php
/**
 * Tests conversion of Font Library file references.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\Source\FontReferences;

/**
 * Verifies font URLs become portable paths and back without touching anything else.
 */
final class FontReferencesTest extends TestCase {
	private const FONTS_URL = 'https://site.test/wp-content/uploads/fonts';

	/**
	 * Converts quoted and parenthesized URLs, and leaves other values alone.
	 */
	public function test_round_trips_font_urls(): void {
		$text = '{"src":["https://site.test/wp-content/uploads/fonts/inter-400.woff2","https://fonts.example/inter.woff"],"css":"@font-face { src: url(http://site.test/wp-content/uploads/fonts/a.woff); }","note":"see https://site.test/wp-content/uploads/fonts/b.ttf"}';

		$portable = FontReferences::to_portable( $text, self::FONTS_URL );

		$this->assertStringContainsString( '"public/design/fonts/inter-400.woff2"', $portable );
		$this->assertStringContainsString( 'url(public/design/fonts/a.woff)', $portable );
		$this->assertStringContainsString( '"https://fonts.example/inter.woff"', $portable, 'An external font keeps its URL.' );
		$this->assertStringContainsString( 'see https://site.test/', $portable, 'Visible text is not rewritten.' );
		$this->assertSame( array( 'inter-400.woff2', 'a.woff' ), FontReferences::find_urls( $text, self::FONTS_URL ) );
		$this->assertSame( array( 'public/design/fonts/inter-400.woff2', 'public/design/fonts/a.woff' ), FontReferences::find_portable( $portable ) );

		$back = FontReferences::to_wordpress( $portable, 'https://other.test/wp-content/uploads/fonts' );
		$this->assertStringContainsString( '"https://other.test/wp-content/uploads/fonts/inter-400.woff2"', $back );
		$this->assertStringContainsString( 'url(https://other.test/wp-content/uploads/fonts/a.woff)', $back );
	}

	/**
	 * Reads a font path only from a whole URL inside the fonts directory.
	 */
	public function test_reads_relative_path_from_a_whole_url(): void {
		$this->assertSame( 'sub/inter.woff2', FontReferences::relative_path( 'http://site.test/wp-content/uploads/fonts/sub/inter.woff2', self::FONTS_URL ) );
		$this->assertNull( FontReferences::relative_path( 'https://site.test/wp-content/uploads/2026/photo.png', self::FONTS_URL ) );
		$this->assertNull( FontReferences::relative_path( 'https://fonts.example/wp-content/uploads/fonts/a.woff2', self::FONTS_URL ) );
		$this->assertNull( FontReferences::relative_path( 'https://site.test/wp-content/uploads/fonts/a.woff2?v=2', self::FONTS_URL ) );
	}

	/**
	 * Turns a portable source into a URL and leaves external ones alone.
	 */
	public function test_converts_a_single_source(): void {
		$this->assertSame( 'https://site.test/wp-content/uploads/fonts/a.woff2', FontReferences::source_to_wordpress( 'public/design/fonts/a.woff2', self::FONTS_URL . '/' ) );
		$this->assertSame( 'https://fonts.example/a.woff2', FontReferences::source_to_wordpress( 'https://fonts.example/a.woff2', self::FONTS_URL ) );
	}

	/**
	 * Does not take a portable media path for a font.
	 */
	public function test_ignores_media_paths(): void {
		$this->assertSame( array(), FontReferences::find_portable( '"public/media/2026/10/photo.png"' ) );
	}
}
