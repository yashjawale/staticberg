<?php
/**
 * Writes the HTML of an alert.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;

/**
 * Writes an alert as the element a group block saves.
 */
final class AlertRenderer implements NodeRendererInterface {
	/**
	 * Renders an alert.
	 *
	 * @param Node                       $node     An {@see AlertBlock}.
	 * @param ChildNodeRendererInterface $children Renders the node's children.
	 * @return HtmlElement
	 * @throws \InvalidArgumentException For any other node.
	 */
	public function render( Node $node, ChildNodeRendererInterface $children ): HtmlElement {
		if ( ! $node instanceof AlertBlock ) {
			throw new \InvalidArgumentException( 'Only alerts can be rendered.' );
		}
		$separator = $children->getInnerSeparator();

		return new HtmlElement(
			'div',
			array( 'class' => 'wp-block-group ' . $node->class_name() ),
			$separator . $children->renderNodes( $node->children() ) . $separator
		);
	}
}
