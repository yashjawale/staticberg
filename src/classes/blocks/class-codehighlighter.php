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
	 * A comment, or a tag with its quoted attributes.
	 *
	 * @var string
	 */
	private const TAG = '#(<!--.*?-->|<(?:[^>"\']|"[^"]*"|\'[^\']*\')*>)#s';

	/**
	 * Highlights the contents of a `code` element.
	 *
	 * @param string $inner    Escaped HTML inside the element.
	 * @param string $language Language named by the block, such as `js`.
	 * @return string|null Escaped HTML, or null to keep the original: an unknown language, contents with an
	 *                     element whose text is not code, or text the highlighter would have changed.
	 */
	public static function highlight( string $inner, string $language ): ?string {
		$highlighter = new Highlighter();
		if ( ! in_array( $language, $highlighter->getSupportedLanguageNames(), true ) ) {
			return null;
		}

		// The editor may write line breaks as elements.
		$inner = (string) preg_replace( '#<br\s*/?>#i', "\n", $inner );
		if ( preg_match( '#<(?:script|style|svg|math)\b#i', $inner ) ) {
			return null;
		}

		// Any other tag is formatting the author added. It comes out while the text is read, and goes back after.
		$code       = '';
		$formatting = array();
		foreach ( (array) preg_split( self::TAG, $inner, -1, PREG_SPLIT_DELIM_CAPTURE ) as $index => $part ) {
			if ( $index % 2 ) {
				$formatting[ strlen( $code ) ] = ( $formatting[ strlen( $code ) ] ?? '' ) . $part;
			} else {
				$code .= str_replace( array( "\r\n", "\r" ), "\n", html_entity_decode( (string) $part, ENT_QUOTES | ENT_HTML5 ) );
			}
		}

		$split  = (string) preg_replace( '/\{(?=[+\-~_*:])|[+\-~_*:](?=\})/', '$0' . self::SPLIT, $code );
		$output = str_replace( self::SPLIT, '', $highlighter->parse( $split, $language ) );
		if ( html_entity_decode( (string) preg_replace( '/<[^>]*>/', '', $output ), ENT_QUOTES | ENT_HTML5 ) !== $code ) {
			return null;
		}
		if ( $formatting ) {
			$output = self::restore( $output, $formatting );
		}

		// WordPress runs shortcodes after blocks are rendered, also inside code.
		return str_replace( array( '[', ']' ), array( '&#91;', '&#93;' ), $output );
	}

	/**
	 * Puts the author's tags back where they were in the text.
	 *
	 * The highlighter's spans are closed before each one and opened again after it, so both stay well nested.
	 *
	 * @param string             $highlighted Highlighted text without the author's tags.
	 * @param array<int, string> $formatting  Tags by their byte position in the text, in ascending order.
	 * @return string Escaped HTML.
	 */
	private static function restore( string $highlighted, array $formatting ): string {
		$positions = array_keys( $formatting );
		$next      = 0;
		$offset    = 0;
		$open      = array();
		$output    = '';
		foreach ( (array) preg_split( self::TAG, $highlighted, -1, PREG_SPLIT_DELIM_CAPTURE ) as $index => $part ) {
			if ( $index % 2 ) {
				if ( str_starts_with( $part, '</' ) ) {
					array_pop( $open );
				} else {
					$open[] = $part;
				}
				$output .= $part;
				continue;
			}

			$text = html_entity_decode( (string) $part, ENT_QUOTES | ENT_HTML5 );
			$end  = $offset + strlen( $text );
			$from = 0;
			while ( isset( $positions[ $next ] ) && $positions[ $next ] < $end ) {
				$to      = $positions[ $next ] - $offset;
				$output .= htmlspecialchars( substr( $text, $from, $to - $from ), ENT_NOQUOTES | ENT_HTML5 )
					. str_repeat( '</span>', count( $open ) ) . $formatting[ $positions[ $next ] ] . implode( '', $open );
				$from    = $to;
				++$next;
			}
			$output .= htmlspecialchars( substr( $text, $from ), ENT_NOQUOTES | ENT_HTML5 );
			$offset  = $end;
		}

		// Tags that close at the very end of the code.
		$output .= $formatting[ $offset ] ?? '';

		// A span opened again right before it closes holds nothing.
		return (string) preg_replace( '#<span class="hl-[^"]*"></span>#', '', $output );
	}
}
