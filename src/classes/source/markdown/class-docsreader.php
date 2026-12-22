<?php
/**
 * Reads the Markdown sections of a portable source.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Discovers documents in the configured section folders and checks every link and image in them.
 */
final class DocsReader {
	/**
	 * Folder whose images any document may use.
	 *
	 * @var string
	 */
	private const IMAGE_FOLDER = 'public/images';

	/**
	 * Reads the sections.
	 *
	 * @param string                                        $directory Source directory.
	 * @param list<array{title: string, directory: string}> $sections  Configured sections.
	 * @return DocsSource Validated documents; empty when there are no sections.
	 * @throws SourceException With a code describing the first problem found; the message names the affected file.
	 */
	public function read( string $directory, array $sections ): DocsSource {
		if ( array() === $sections ) {
			return new DocsSource();
		}

		$documents = array();
		$images    = $this->images( $directory, self::IMAGE_FOLDER );
		foreach ( $sections as $position => $section ) {
			$folder = $section['directory'];
			$found  = $this->documents( $directory, $folder );
			$index  = $folder . '/index.md';
			if ( ! isset( $found[ $index ] ) ) {
				throw SourceException::create( 'missing_reference', __( 'Each documentation section needs an index.md as its landing page.', 'staticberg' ), $index );
			}
			// The section title labels the section in navigation, and names the landing page unless it names itself.
			$landing         = $found[ $index ];
			$found[ $index ] = $landing->placed(
				'' === $landing->title ? $section['title'] : $landing->title,
				$position + 1,
				'' === $landing->nav_label ? $section['title'] : $landing->nav_label
			);
			$documents      += $this->order( $found, $folder );
			$images         += $this->images( $directory, $folder );
		}

		// Parents before children, so importing them in order always finds the parent.
		uasort( $documents, static fn( MarkdownDocument $a, MarkdownDocument $b ): int => array( substr_count( $a->path, '/' ), $a->path ) <=> array( substr_count( $b->path, '/' ), $b->path ) );

		return new DocsSource( $sections, $documents, $this->check_targets( $documents, $images ) );
	}

	/**
	 * Parses the documents of one section.
	 *
	 * @param string $directory Source directory.
	 * @param string $folder    Section folder.
	 * @return array<string, MarkdownDocument> Documents by source path.
	 * @throws SourceException When the folder is missing or a document is invalid.
	 */
	private function documents( string $directory, string $folder ): array {
		if ( ! is_dir( $directory . '/' . $folder ) || is_link( $directory . '/' . $folder ) ) {
			throw SourceException::create( 'missing_reference', __( 'The documentation section folder does not exist. Markdown folders are not part of an export; keep them from your repository.', 'staticberg' ), $folder );
		}

		$documents = array();
		$paths     = array();
		foreach ( $this->files( $directory . '/' . $folder ) as $relative => $absolute ) {
			$file = $folder . '/' . $relative;
			if ( ! preg_match( '/\.(?:md|markdown|mdx)$/i', $relative ) ) {
				continue;
			}
			// Skipping a differently spelled extension would silently leave a document out.
			if ( ! str_ends_with( $relative, '.md' ) ) {
				throw SourceException::create( 'unsupported_file', __( 'Markdown documents must use the .md extension.', 'staticberg' ), $file );
			}
			$document = MarkdownDocument::parse( $file, SourceFilesystem::read_file( $absolute ) );
			if ( isset( $paths[ $document->path ] ) ) {
				throw SourceException::create( 'path_collision', sprintf( /* translators: %s: other source file. */ __( 'This file would have the same address as %s.', 'staticberg' ), $paths[ $document->path ] ), $file );
			}
			$paths[ $document->path ] = $file;
			$documents[ $file ]       = $document;
		}

		foreach ( $documents as $file => $document ) {
			$parent = dirname( $document->path );
			if ( '.' !== $parent && ! isset( $paths[ $parent ] ) ) {
				throw SourceException::create( 'missing_reference', __( 'Each documentation folder needs an index.md as its landing page.', 'staticberg' ), $parent . '/index.md' );
			}
			// Only the section's landing page may take its title from elsewhere.
			if ( '' === $document->title && $folder . '/index.md' !== $file ) {
				throw SourceException::create( 'invalid_file', __( 'The frontmatter needs a "title".', 'staticberg' ), $file );
			}
		}

		return $documents;
	}

	/**
	 * Gives sibling pages consecutive positions: by their `order`, then those without one by filename.
	 *
	 * @param array<string, MarkdownDocument> $documents Documents of one section.
	 * @param string                          $folder    Section folder, whose landing page already has its position.
	 * @return array<string, MarkdownDocument> The same documents, each with an order.
	 */
	private function order( array $documents, string $folder ): array {
		$siblings = array();
		foreach ( $documents as $file => $document ) {
			if ( $folder !== $document->path ) {
				$siblings[ dirname( $document->path ) ][ $file ] = $document;
			}
		}

		foreach ( $siblings as $group ) {
			uasort( $group, static fn( MarkdownDocument $a, MarkdownDocument $b ): int => array( null === $a->order, $a->order, $a->path ) <=> array( null === $b->order, $b->order, $b->path ) );
			$position = 0;
			foreach ( $group as $file => $document ) {
				$documents[ $file ] = $document->placed( $document->title, ++$position, $document->nav_label );
			}
		}

		return $documents;
	}

	/**
	 * Lists the images a folder offers.
	 *
	 * @param string $directory Source directory.
	 * @param string $folder    Folder relative to it.
	 * @return array<string, string> Absolute path by source path.
	 * @throws SourceException With code `invalid_path` for a symlinked folder or file.
	 */
	private function images( string $directory, string $folder ): array {
		// A symlinked folder could point outside the source; the files inside are checked while listing.
		if ( is_link( $directory . '/public' ) || is_link( $directory . '/' . $folder ) ) {
			throw SourceException::create( 'invalid_path', __( 'Symlinks and special files are not allowed in source.', 'staticberg' ), $folder );
		}

		$images = array();
		foreach ( $this->files( $directory . '/' . $folder ) as $relative => $absolute ) {
			// SVG is left out because it can carry scripts that would run on the published site's origin.
			if ( preg_match( '/\.(?:png|jpe?g|gif|webp|avif)$/i', $relative ) ) {
				$images[ $folder . '/' . $relative ] = $absolute;
			}
		}

		return $images;
	}

	/**
	 * Lists a folder's files, ignoring hidden ones.
	 *
	 * @param string $folder Absolute folder path; it may be missing.
	 * @return array<string, string> Absolute path by relative path.
	 */
	private function files( string $folder ): array {
		return SourceFilesystem::list_files( $folder, static fn( string $relative ): bool => ! str_starts_with( basename( $relative ), '.' ) );
	}

	/**
	 * Converts every document once, so a bad link or unsupported markup is reported before anything is imported.
	 *
	 * @param array<string, MarkdownDocument> $documents Documents by source path.
	 * @param array<string, string>           $images    Available images.
	 * @return array<string, string> The images that documents use.
	 * @throws SourceException With code `unsupported_feature` or `missing_reference`.
	 */
	private function check_targets( array $documents, array $images ): array {
		$links    = new MarkdownLinks( $documents, $images );
		$renderer = new MarkdownRenderer();
		$used     = array();
		foreach ( $documents as $file => $document ) {
			$renderer->render(
				$document,
				$document->title,
				static function ( string $target, bool $is_image ) use ( $links, $file, $images, &$used ): string {
					$resolved = $links->resolve( $target, $is_image, $file );
					if ( MarkdownLinks::IMAGE === $resolved['type'] ) {
						$used[ $resolved['value'] ] = $images[ $resolved['value'] ];
					}

					return $target;
				}
			);
		}
		ksort( $used, SORT_STRING );

		return $used;
	}
}
