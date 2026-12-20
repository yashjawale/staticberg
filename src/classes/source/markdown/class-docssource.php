<?php
/**
 * The validated Markdown part of a portable source.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Sections, documents, and the images they use, already checked so that importing them cannot fail on a bad link.
 */
final readonly class DocsSource {
	/**
	 * Creates the model.
	 *
	 * @param list<array{title: string, directory: string}> $sections  Sections in navigation order.
	 * @param array<string, MarkdownDocument>               $documents Documents by source path, parents before children; every one has a title and an order.
	 * @param array<string, string>                         $images    Absolute path of each referenced image, by source path.
	 */
	public function __construct(
		public array $sections = array(),
		public array $documents = array(),
		public array $images = array()
	) {}

	/**
	 * Lists the pages the documents become.
	 *
	 * @return array<string, true> Set of page paths.
	 */
	public function page_paths(): array {
		return array_fill_keys( array_column( $this->documents, 'path' ), true );
	}
}
