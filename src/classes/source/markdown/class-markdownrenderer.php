<?php
/**
 * Converts Markdown into page content WordPress can render.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ThematicBreak;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\DefaultAttributes\DefaultAttributesExtension;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\Extension\HeadingPermalink\HeadingPermalinkExtension;
use League\CommonMark\Extension\TaskList\TaskListItemMarker;
use League\CommonMark\Node\StringContainerHelper;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Renderer\HtmlRenderer;

/**
 * GitHub Flavored Markdown with heading anchors and alerts, as WordPress blocks, with every link and image checked.
 *
 * Raw HTML is allowed with GitHub's tag filter, which shows tags such as `script` and `iframe` as text.
 * It is not a sanitizer: importing requires a user who may post unfiltered HTML, so Markdown is trusted
 * as much as the Gutenberg files of a source.
 */
final class MarkdownRenderer {
	/**
	 * Keeps an image inside the content width wherever it is, including ones that are not an image block.
	 *
	 * @var string
	 */
	private const IMAGE_STYLE = 'max-width:100%';

	/**
	 * Renders a document as blocks.
	 *
	 * @param MarkdownDocument $document Document to render.
	 * @param string           $title    Page title; a first `#` heading that only repeats it is dropped, as the theme shows the title.
	 * @param \Closure         $url      Receives a target and whether it is an image, `fn( string $target, bool $is_image ): string`, and returns the address to write.
	 * @return string Block markup.
	 * @throws SourceException With code `invalid_file` for text that cannot be parsed, or whatever `$url` throws.
	 */
	public function render( MarkdownDocument $document, string $title, \Closure $url ): string {
		$alignment = array();
		foreach ( array( 'left', 'center', 'right' ) as $side ) {
			// What the table block writes for an aligned column.
			$alignment[ $side ] = array(
				'class'      => 'has-text-align-' . $side,
				'data-align' => $side,
			);
		}
		$environment = new Environment(
			array(
				'html_input'         => 'allow',
				// Unsafe targets are refused by the URL callback; this is a second line of defense.
				'allow_unsafe_links' => false,
				'max_nesting_level'  => 100,
				'heading_permalink'  => array(
					'apply_id_to_heading' => true,
					'insert'              => 'none',
					'id_prefix'           => '',
					'fragment_prefix'     => '',
				),
				// The classes the block editor writes, which themes style.
				'default_attributes' => array(
					Heading::class       => array( 'class' => 'wp-block-heading' ),
					ListBlock::class     => array( 'class' => 'wp-block-list' ),
					BlockQuote::class    => array( 'class' => 'wp-block-quote' ),
					ThematicBreak::class => array( 'class' => 'wp-block-separator has-alpha-channel-opacity' ),
					Image::class         => array( 'style' => self::IMAGE_STYLE ),
				),
				'table'              => array( 'alignment_attributes' => $alignment ),
			)
		);
		$environment->addExtension( new CommonMarkCoreExtension() );
		$environment->addExtension( new GithubFlavoredMarkdownExtension() );
		$environment->addExtension( new HeadingPermalinkExtension() );
		$environment->addExtension( new DefaultAttributesExtension() );
		MarkdownBlockRenderer::register( $environment );

		try {
			$tree = ( new MarkdownParser( $environment ) )->parse( $document->body );
		} catch ( \League\CommonMark\Exception\CommonMarkException $exception ) {
			throw SourceException::create( 'invalid_file', __( 'The Markdown could not be parsed.', 'staticberg' ), $document->file, $exception );
		}

		$first = $tree->firstChild();
		if ( $first instanceof Heading && 1 === $first->getLevel() && trim( StringContainerHelper::getChildText( $first ) ) === $title ) {
			$first->detach();
		}
		// Before link checks, while the quotes' line numbers still match the source.
		MarkdownAlerts::apply( $tree, $document->body );

		// Collected first because detaching a node while walking the tree would end the walk early.
		$empty = array();
		foreach ( $tree->iterator() as $node ) {
			if ( $node instanceof HtmlBlock || $node instanceof HtmlInline ) {
				$node->setLiteral( $this->html( $node->getLiteral(), $url ) );
				if ( '' === trim( $node->getLiteral() ) ) {
					$empty[] = $node;
				}
			} elseif ( $node instanceof Link || $node instanceof Image ) {
				$node->setUrl( $url( $node->getUrl(), $node instanceof Image ) );
			} elseif ( $node instanceof TaskListItemMarker ) {
				// GitHub's class name, on the item holding the paragraph that starts with the checkbox.
				$node->parent()?->parent()?->data->set( 'attributes/class', 'task-list-item' );
			}
		}
		foreach ( $empty as $node ) {
			$node->detach();
		}

		return $this->protect( trim( ( new HtmlRenderer( $environment ) )->renderDocument( $tree )->getContent() ) );
	}

	/**
	 * Applies the rules for Markdown links and images to the ones written as HTML.
	 *
	 * @param string   $html Raw HTML from the document: a block, or a single inline tag.
	 * @param \Closure $url  The callback given to {@see self::render()}.
	 * @return string The HTML, without comments.
	 * @throws SourceException Whatever `$url` throws.
	 */
	private function html( string $html, \Closure $url ): string {
		// Comments are not content (tools use them for directives), and one shaped like a block comment
		// would break the page's blocks. An unclosed one is shown as text for the same reason.
		$html = str_replace( '<!--', '&lt;!--', (string) preg_replace( '/<!--.*?-->/s', '', $html ) );
		if ( ! preg_match( '/<(?:a|img)[\s\/>]/i', $html ) ) {
			return $html;
		}

		$tags = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag() ) {
			$is_image = 'IMG' === $tags->get_tag();
			if ( ! $is_image && 'A' !== $tags->get_tag() ) {
				continue;
			}
			$attribute = $is_image ? 'src' : 'href';
			$target    = $tags->get_attribute( $attribute );
			if ( is_string( $target ) ) {
				$resolved = $url( $target, $is_image );
				if ( $resolved !== $target ) {
					$tags->set_attribute( $attribute, $resolved );
				}
			}
			if ( $is_image && null === $tags->get_attribute( 'style' ) ) {
				$tags->set_attribute( 'style', self::IMAGE_STYLE );
			}
		}

		return $tags->get_updated_html();
	}

	/**
	 * Stops WordPress's content filters from acting on text that only documents something.
	 *
	 * Shortcodes run even inside code samples, and a URL alone on a line of one, or alone in a line or
	 * paragraph written as HTML, would be fetched and replaced by an embed. Character references display
	 * the same but match neither filter.
	 *
	 * @param string $html Rendered blocks.
	 * @return string The same page content.
	 */
	private function protect( string $html ): string {
		$html = str_replace( array( '[', ']' ), array( '&#91;', '&#93;' ), $html );
		$html = (string) preg_replace_callback(
			'#<pre[\s>].*?</pre>#is',
			static fn( array $block ): string => str_replace( '://', '&#58;//', $block[0] ),
			$html
		);

		return (string) preg_replace( '#((?:^|<p(?:\s[^>]*)?>)\s*https?):(?=//[^\s<>"]+\s*(?:$|</p>))#mi', '$1&#58;', $html );
	}
}
