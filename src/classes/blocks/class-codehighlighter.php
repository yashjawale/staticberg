<?php
/**
 * Colors the text of a code sample.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Tempest\Highlight\Highlighter;

/**
 * Turns the escaped contents of a `code` element into the same text with `hl-*` spans.
 *
 * The highlighter is meant for its own authors' samples, so it reads sequences such as `{+ +}` as directions
 * to mark up text and hide the braces. A code sample has to stay exactly as written: a placeholder keeps
 * those sequences from matching, and any result whose text differs from the input is discarded.
 */
final class CodeHighlighter {
	/**
	 * A private-use character that splits the highlighter's markers and is removed from its output.
	 *
	 * @var string
	 */
	private const SPLIT = "\u{E000}";

	/**
	 * Highlights the contents of a `code` element.
	 *
	 * @param string $inner    Escaped HTML inside the element.
	 * @param string $language Language named by the block, such as `js`.
	 * @return string|null Escaped HTML, or null to keep the original: an unknown language, contents that
	 *                     carry formatting of their own, or text the highlighter would have changed.
	 */
	public static function highlight( string $inner, string $language ): ?string {
		$highlighter = new Highlighter();
		if ( ! in_array( $language, $highlighter->getSupportedLanguageNames(), true ) ) {
			return null;
		}

		// The editor may write line breaks as elements. Any other tag is formatting the author added.
		$inner = (string) preg_replace( '#<br\s*/?>#i', "\n", $inner );
		if ( str_contains( $inner, '<' ) ) {
			return null;
		}
		$code = str_replace( array( "\r\n", "\r" ), "\n", html_entity_decode( $inner, ENT_QUOTES | ENT_HTML5 ) );

		$split  = (string) preg_replace( '/\{(?=[+\-~_*:])|[+\-~_*:](?=\})/', '$0' . self::SPLIT, $code );
		$output = str_replace( self::SPLIT, '', $highlighter->parse( $split, $language ) );
		if ( html_entity_decode( (string) preg_replace( '/<[^>]*>/', '', $output ), ENT_QUOTES | ENT_HTML5 ) !== $code ) {
			return null;
		}

		// WordPress runs shortcodes after blocks are rendered, also inside code.
		return str_replace( array( '[', ']' ), array( '&#91;', '&#93;' ), $output );
	}
}
