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

/**
 * Turns a quote that starts with a marker such as `[!NOTE]` into a labelled quote, and styles it.
 *
 * As on GitHub, the marker must be alone on the first line of a quote that is not inside anything else.
 * The result stays a quote block, so a theme styles it like its other quotes.
 */
final class MarkdownAlerts {
	/**
	 * GitHub's color for each kind of alert, the starting point of the default colors.
	 *
	 * @var array<string, string>
	 */
	private const COLORS = array(
		'note'      => '#0969da',
		'tip'       => '#1a7f37',
		'important' => '#8250df',
		'warning'   => '#9a6700',
		'caution'   => '#cf222e',
	);

	/**
	 * Labels every alert of a parsed document.
	 *
	 * @param Document $tree     Parsed document.
	 * @param string   $markdown The Markdown it was parsed from.
	 */
	public static function apply( Document $tree, string $markdown ): void {
		$lines = explode( "\n", $markdown );
		foreach ( $tree->children() as $quote ) {
			if ( ! $quote instanceof BlockQuote ) {
				continue;
			}
			// The source line is checked, because an escaped `\[!NOTE]` parses to the same text.
			if ( ! preg_match( '/\A {0,3}> ?\[!(' . implode( '|', array_keys( self::COLORS ) ) . ')\]\s*\z/i', $lines[ $quote->getStartLine() - 1 ] ?? '', $matches ) ) {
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

			$type = strtolower( $matches[1] );
			// GitHub's class names, so styles written for its pages apply too.
			$quote->data->set( 'attributes/class', "wp-block-quote markdown-alert markdown-alert-{$type}" );
			$label = new Strong();
			$label->appendChild( new Text( self::label( $type ) ) );
			$title = new Paragraph();
			$title->data->set( 'attributes/class', 'markdown-alert-title' );
			$title->appendChild( $label );
			$quote->prependChild( $title );
		}
	}

	/**
	 * Gets the styles that tell the kinds apart.
	 *
	 * A theme sets `settings.custom.staticberg.alert` in `theme.json` to change a kind's color or the border's
	 * `width`; WordPress turns those into the properties read here, so style variations can change them too.
	 *
	 * @return string CSS.
	 */
	public static function css(): string {
		$css = '.wp-block-quote.markdown-alert{border-inline-start:var(--wp--custom--staticberg--alert--width,4px) solid var(--staticberg-alert)}.markdown-alert-title{color:var(--staticberg-alert)}';
		foreach ( self::COLORS as $type => $color ) {
			// Mixing in the text color keeps the default readable on light and dark themes.
			$default = "color-mix(in srgb,{$color} 70%,currentColor)";
			// No specificity, so any theme rule overrides these colors.
			$css .= ":where(.markdown-alert-{$type}){--staticberg-alert:var(--wp--custom--staticberg--alert--{$type},{$default})}";
		}

		return $css;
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
