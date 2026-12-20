<?php
/**
 * Converts Markdown into page content WordPress can render.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\Extension\HeadingPermalink\HeadingPermalinkExtension;
use League\CommonMark\Node\StringContainerHelper;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Renderer\HtmlRenderer;

/**
 * GitHub Flavored Markdown with heading anchors, no raw HTML, and every link and image checked.
 */
final class MarkdownRenderer {
	/**
	 * Renders a document as one Custom HTML block.
	 *
	 * @param MarkdownDocument $document Document to render.
	 * @param string           $title    Page title; a first `#` heading that only repeats it is dropped, as the theme shows the title.
	 * @param \Closure         $url      Receives a target and whether it is an image, `fn( string $target, bool $is_image ): string`, and returns the address to write.
	 * @return string Block markup.
	 * @throws SourceException With code `unsupported_feature` for raw HTML, `invalid_file` for text that cannot be parsed, or whatever `$url` throws.
	 */
	public function render( MarkdownDocument $document, string $title, \Closure $url ): string {
		$environment = new Environment(
			array(
				// Raw HTML is rejected below, and unsafe links by the URL callback; these are a second line of defense.
				'html_input'         => 'escape',
				'allow_unsafe_links' => false,
				'max_nesting_level'  => 100,
				'heading_permalink'  => array(
					'apply_id_to_heading' => true,
					'insert'              => 'none',
					'id_prefix'           => '',
					'fragment_prefix'     => '',
				),
			)
		);
		$environment->addExtension( new CommonMarkCoreExtension() );
		$environment->addExtension( new GithubFlavoredMarkdownExtension() );
		$environment->addExtension( new HeadingPermalinkExtension() );

		try {
			$tree = ( new MarkdownParser( $environment ) )->parse( $document->body );
		} catch ( \League\CommonMark\Exception\CommonMarkException $exception ) {
			throw SourceException::create( 'invalid_file', __( 'The Markdown could not be parsed.', 'staticberg' ), $document->file, $exception );
		}

		$first = $tree->firstChild();
		if ( $first instanceof Heading && 1 === $first->getLevel() && trim( StringContainerHelper::getChildText( $first ) ) === $title ) {
			$first->detach();
		}

		// Collected first because detaching a node while walking the tree would end the walk early.
		$comments = array();
		foreach ( $tree->iterator() as $node ) {
			if ( $node instanceof HtmlBlock || $node instanceof HtmlInline ) {
				// Comments are not content (tools use them for directives), so they are dropped rather than refused.
				if ( ! preg_match( '/\A\s*(?:<!--(?:(?!-->).)*-->\s*)+\z/s', $node->getLiteral() ) ) {
					throw SourceException::create(
						'unsupported_feature',
						sprintf(
							/* translators: %s: start of the HTML found. */
							__( 'Raw HTML is not supported in Markdown ("%s"). Use Markdown syntax, or put HTML examples in a code block.', 'staticberg' ),
							mb_strimwidth( trim( $node->getLiteral() ), 0, 40, '…' )
						),
						$document->file
					);
				}
				$comments[] = $node;
			} elseif ( $node instanceof Link || $node instanceof Image ) {
				$node->setUrl( $url( $node->getUrl(), $node instanceof Image ) );
			}
		}
		foreach ( $comments as $comment ) {
			$comment->detach();
		}

		return "<!-- wp:html -->\n" . $this->protect( trim( ( new HtmlRenderer( $environment ) )->renderDocument( $tree )->getContent() ) ) . "\n<!-- /wp:html -->";
	}

	/**
	 * Stops WordPress's content filters from acting on text that only documents something.
	 *
	 * Shortcodes run even inside code samples, and a URL alone on a line of one would be fetched and
	 * replaced by an embed. Character references display the same but match neither filter.
	 *
	 * @param string $html Rendered HTML, which holds no raw HTML from the author.
	 * @return string The same page content.
	 */
	private function protect( string $html ): string {
		$html = str_replace( array( '[', ']' ), array( '&#91;', '&#93;' ), $html );

		return (string) preg_replace_callback(
			'#<pre>.*?</pre>#s',
			static fn( array $block ): string => str_replace( '://', '&#58;//', $block[0] ),
			$html
		);
	}
}
