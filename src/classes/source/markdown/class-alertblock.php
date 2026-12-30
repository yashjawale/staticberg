<?php
/**
 * An alert in a parsed Markdown document.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

use League\CommonMark\Node\Block\AbstractBlock;

/**
 * Takes the place of a quote that {@see MarkdownAlerts} recognized, so that it is not rendered as a quote.
 */
final class AlertBlock extends AbstractBlock {
	/**
	 * Creates an empty alert.
	 *
	 * @param string $type Kind of alert, such as `note`.
	 */
	public function __construct( public readonly string $type ) {
		parent::__construct();
	}

	/**
	 * Gets the classes of the alert, GitHub's, so styles written for its pages apply too.
	 *
	 * @return string
	 */
	public function class_name(): string {
		return "markdown-alert markdown-alert-{$this->type}";
	}
}
