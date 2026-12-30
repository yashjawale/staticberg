<?php
/**
 * GitHub's alerts: notes, tips, and warnings written as quotes.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Inline\Strong;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use Staticberg\Alerts;

/**
 * Turns a quote that starts with a marker such as `[!NOTE]` into a titled alert.
 *
 * As on GitHub, the marker must be alone on the first line of a quote that is not inside anything else.
 */
final class MarkdownAlerts {
	/**
	 * Replaces every quote of a parsed document that is an alert.
	 *
	 * @param Document $tree     Parsed document.
	 * @param string   $markdown The Markdown it was parsed from.
	 */
	public static function apply( Document $tree, string $markdown ): void {
		$lines = explode( "\n", $markdown );
		// Collected first because replacing a node while walking the list would end the walk early.
		foreach ( iterator_to_array( $tree->children(), false ) as $quote ) {
			if ( ! $quote instanceof BlockQuote ) {
				continue;
			}
			// The source line is checked, because an escaped `\[!NOTE]` parses to the same text.
			if ( ! preg_match( '/\A {0,3}> ?\[!(' . implode( '|', array_keys( Alerts::COLORS ) ) . ')\]\s*\z/i', $lines[ $quote->getStartLine() - 1 ] ?? '', $matches ) ) {
				continue;
			}
			$paragraph = $quote->firstChild();
			if ( ! $paragraph instanceof Paragraph ) {
				continue;
			}
			$marker = $paragraph->firstChild();
			// A marker with nothing after it is only a quote.
			if ( ! $marker instanceof Text || ( null === $marker->next() && null === $paragraph->next() ) ) {
				continue;
			}

			$break = $marker->next();
			$marker->detach();
			if ( $break instanceof Newline ) {
				$break->detach();
			}
			if ( ! $paragraph->hasChildren() ) {
				$paragraph->detach();
			}

			$alert = new AlertBlock( strtolower( $matches[1] ) );
			$label = new Strong();
			$label->appendChild( new Text( self::label( $alert->type ) ) );
			$title = new Paragraph();
			$title->data->set( 'attributes/class', 'markdown-alert-title' );
			$title->appendChild( $label );
			$alert->replaceChildren( array( $title, ...iterator_to_array( $quote->children(), false ) ) );
			$quote->replaceWith( $alert );
		}
	}

	/**
	 * Gets the title of an alert, translated into the site's language at import.
	 *
	 * @param string $type Kind of alert.
	 * @return string
	 */
	private static function label( string $type ): string {
		return match ( $type ) {
			'note'      => __( 'Note', 'staticberg' ),
			'tip'       => __( 'Tip', 'staticberg' ),
			'important' => __( 'Important', 'staticberg' ),
			'warning'   => __( 'Warning', 'staticberg' ),
			default     => __( 'Caution', 'staticberg' ),
		};
	}
}
