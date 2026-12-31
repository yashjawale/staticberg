<?php
/**
 * Labels CommonMark's HTML as WordPress blocks.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\CommonMark\Node\Block\ThematicBreak;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\CommonMark\Renderer\Block\BlockQuoteRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Block\FencedCodeRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Block\HeadingRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Block\HtmlBlockRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Block\IndentedCodeRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Block\ListBlockRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Block\ListItemRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Block\ThematicBreakRenderer;
use League\CommonMark\Extension\DisallowedRawHtml\DisallowedRawHtmlRenderer;
use League\CommonMark\Extension\Table\Table;
use League\CommonMark\Extension\Table\TableRenderer;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\Block\ParagraphRenderer;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;
use League\Config\ConfigurationAwareInterface;
use League\Config\ConfigurationInterface;

/**
 * Wraps the library's renderer for one kind of node, so WordPress loads the theme's styles for it.
 *
 * The library renders nested nodes through the same renderers, so code in a list item becomes a code
 * block inside the list item block without walking the document here.
 */
final class MarkdownBlockRenderer implements NodeRendererInterface, ConfigurationAwareInterface {
	/**
	 * Creates a wrapper.
	 *
	 * @param NodeRendererInterface $renderer Library renderer that writes the HTML.
	 * @param string                $block    Name of the block the node becomes.
	 */
	public function __construct(
		private readonly NodeRendererInterface $renderer,
		private readonly string $block
	) {}

	/**
	 * Wraps every kind of block node the parser produces.
	 *
	 * @param Environment $environment Environment to add the renderers to.
	 */
	public static function register( Environment $environment ): void {
		$renderers = array(
			Heading::class       => array( new HeadingRenderer(), 'core/heading' ),
			Paragraph::class     => array( new ParagraphRenderer(), 'core/paragraph' ),
			ListBlock::class     => array( new ListBlockRenderer(), 'core/list' ),
			ListItem::class      => array( new ListItemRenderer(), 'core/list-item' ),
			BlockQuote::class    => array( new BlockQuoteRenderer(), 'core/quote' ),
			FencedCode::class    => array( new FencedCodeRenderer(), 'core/code' ),
			IndentedCode::class  => array( new IndentedCodeRenderer(), 'core/code' ),
			Table::class         => array( new TableRenderer(), 'core/table' ),
			ThematicBreak::class => array( new ThematicBreakRenderer(), 'core/separator' ),
			// This replaces the GitHub Flavored Markdown renderer for HTML blocks, so its tag filter is kept.
			HtmlBlock::class     => array( new DisallowedRawHtmlRenderer( new HtmlBlockRenderer() ), 'core/html' ),
		);
		foreach ( $renderers as $node => list( $renderer, $block ) ) {
			// The priority only has to be above the library's own renderers.
			$environment->addRenderer( $node, new self( $renderer, $block ), 100 );
		}
		$environment->addRenderer( AlertBlock::class, new self( new AlertRenderer(), 'core/group' ), 100 );
	}

	/**
	 * Passes the parser's configuration to the wrapped renderer, which the environment cannot reach itself.
	 *
	 * @param ConfigurationInterface $configuration Configuration.
	 */
	public function setConfiguration( ConfigurationInterface $configuration ): void {
		if ( $this->renderer instanceof ConfigurationAwareInterface ) {
			$this->renderer->setConfiguration( $configuration );
		}
	}

	/**
	 * Renders a node as a block.
	 *
	 * @param Node                       $node     Node to render.
	 * @param ChildNodeRendererInterface $children Renders the node's children.
	 * @return string Block markup, or bare text for a paragraph of a tight list.
	 */
	public function render( Node $node, ChildNodeRendererInterface $children ): string {
		$output = $this->renderer->render( $node, $children );
		// A tight list shows a paragraph as text of its list item, not as a paragraph.
		if ( $node instanceof Paragraph && ! $output instanceof HtmlElement ) {
			return (string) $output;
		}

		$block      = $this->block;
		$attributes = array();
		if ( $node instanceof AlertBlock ) {
			$attributes['className'] = $node->class_name();
		} elseif ( $node instanceof Paragraph && $node->data->has( 'attributes/class' ) ) {
			// The editor drops a class the block's attributes do not name. Only an alert's title has one.
			$attributes['className'] = $node->data->get( 'attributes/class' );
		} elseif ( $node instanceof Heading && 2 !== $node->getLevel() ) {
			$attributes['level'] = $node->getLevel();
		} elseif ( $node instanceof ListBlock && ListBlock::TYPE_ORDERED === $node->getListData()->type ) {
			$attributes['ordered'] = true;
			if ( 1 !== $node->getListData()->start ) {
				$attributes['start'] = $node->getListData()->start;
			}
		} elseif ( $node instanceof FencedCode || $node instanceof IndentedCode ) {
			// The library's attribute settings reach the inner `code`, but themes style the `pre`.
			$classes = 'wp-block-code';
			$code    = $output->getContents( false );
			if ( $code instanceof HtmlElement ) {
				// Core's code block keeps a class only on `pre`; a language left on `code` makes the block invalid in the editor.
				// Code with no language is plain text, so it gets the copy button too.
				$language                = preg_match( '/(?:^|\s)(language-\S+)/', (string) $code->getAttribute( 'class' ), $named ) ? $named[1] : 'language-text';
				$attributes['className'] = $language;
				$classes                .= ' ' . $language;
				// The final newline is the fence's, and the editor shows it as an empty line.
				$output->setContents( new HtmlElement( 'code', array(), (string) preg_replace( '/\n\z/', '', $code->getContents() ) ) );
			}
			$output->setAttribute( 'class', $classes );
		} elseif ( $node instanceof Table ) {
			$attributes['hasFixedLayout'] = false;
			$output                       = new HtmlElement( 'figure', array( 'class' => 'wp-block-table' ), $output );
		} elseif ( $node instanceof Paragraph && $this->is_image( $node ) ) {
			// An image block limits the image to the content width, as themes expect.
			$block  = 'core/image';
			$output = new HtmlElement( 'figure', array( 'class' => 'wp-block-image' ), $output->getContents() );
		}

		return get_comment_delimited_block_content( $block, $attributes, "\n" . $output . "\n" );
	}

	/**
	 * Checks whether a paragraph holds one image, with or without a link, and nothing else.
	 *
	 * @param Paragraph $paragraph Paragraph.
	 * @return bool
	 */
	private function is_image( Paragraph $paragraph ): bool {
		$child = $paragraph->firstChild();
		if ( null === $child || $child !== $paragraph->lastChild() ) {
			return false;
		}
		if ( $child instanceof Link && $child->firstChild() === $child->lastChild() ) {
			$child = $child->firstChild();
		}

		return $child instanceof Image;
	}
}
