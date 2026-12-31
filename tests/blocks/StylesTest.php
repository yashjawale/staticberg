<?php
/**
 * Tests of the plugin's style sheets for blocks.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\Alerts;

/**
 * Checks what CSS cannot say for itself: the lists that have to agree.
 */
final class StylesTest extends TestCase {
	/**
	 * Gets a style sheet of the plugin.
	 *
	 * @param string $path Path within `src/`.
	 * @return string
	 */
	private function css( string $path ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/' . $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a local file without WordPress.
	}

	/**
	 * Gets the color of each kind of token in a style sheet, on one line.
	 *
	 * @param string $css Style sheet.
	 * @return array<string, string>
	 */
	private function colors( string $css ): array {
		preg_match_all( '/--code--(\w+),(.*?);/', (string) preg_replace( '/\s+/', '', $css ), $found );

		return array_combine( $found[1], $found[2] );
	}

	/**
	 * The editor marks tokens another way than the page does, so their colors are written twice.
	 */
	public function test_the_editor_colors_tokens_as_the_page_does(): void {
		$page   = $this->css( 'frontend/code.css' );
		$editor = $this->css( 'editor/style.scss' );
		preg_match_all( '/\.hl-([a-z]+)/', $page, $page_classes );
		preg_match_all( '/::highlight\(staticberg-hl-([a-z]+)\)/', $editor, $editor_classes );

		self::assertNotEmpty( $this->colors( $page ) );
		self::assertSame( $this->colors( $page ), $this->colors( str_replace( 'var(--staticberg-code-text, currentcolor)', 'currentcolor', $editor ) ) );
		self::assertSame( $page_classes[1], $editor_classes[1] );
	}

	/**
	 * Every kind of alert has a color.
	 */
	public function test_every_alert_kind_has_a_color(): void {
		$css = $this->css( 'frontend/alerts.css' );
		foreach ( array_keys( Alerts::ICONS ) as $kind ) {
			self::assertStringContainsString( "--wp--custom--staticberg--alert--{$kind},", $css );
		}
	}
}
