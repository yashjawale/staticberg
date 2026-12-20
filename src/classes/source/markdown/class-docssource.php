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

	/**
	 * Arranges the documents as the navigation menu lists them.
	 *
	 * @return list<array{document: MarkdownDocument, children: list<mixed>}> Sections in configured order, each with its visible pages; `children` has the same shape.
	 */
	public function menu(): array {
		$children = array();
		foreach ( $this->documents as $document ) {
			$children[ dirname( $document->path ) ][] = $document;
		}

		// A section's landing page has no parent folder, which dirname() reports as ".".
		return $this->branch( $children, '.' );
	}

	/**
	 * Builds one level of the menu. A hidden page takes its whole subtree with it.
	 *
	 * @param array<string, list<MarkdownDocument>> $children Documents by parent page path.
	 * @param string                                $path     Parent page path.
	 * @return list<array{document: MarkdownDocument, children: list<mixed>}> Visible entries in order.
	 */
	private function branch( array $children, string $path ): array {
		$documents = array_filter( $children[ $path ] ?? array(), static fn( MarkdownDocument $document ): bool => ! $document->hidden );
		usort( $documents, static fn( MarkdownDocument $a, MarkdownDocument $b ): int => $a->order <=> $b->order );

		return array_map(
			fn( MarkdownDocument $document ): array => array(
				'document' => $document,
				'children' => $this->branch( $children, $document->path ),
			),
			$documents
		);
	}
}
