<?php
/**
 * Tracks the font files that exported design depends on.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Converts font file URLs to portable paths and later writes only the files that were referenced.
 *
 * Fonts are not attachments, so unlike {@see ExportedMedia} there is no database record to look up:
 * a file in WordPress's fonts directory is identified by its path alone.
 */
final class ExportedFonts {
	/**
	 * Referenced paths relative to the fonts directory, in order of first use.
	 *
	 * @var array<string, true>
	 */
	private array $paths = array();

	/**
	 * Creates a collector.
	 *
	 * @param string $fonts_dir Absolute fonts directory.
	 * @param string $fonts_url Base URL of the fonts directory.
	 */
	public function __construct(
		private readonly string $fonts_dir,
		private readonly string $fonts_url
	) {}

	/**
	 * Replaces every font file URL in a text with a portable path, and remembers the files.
	 *
	 * @param string $text          Block markup or JSON.
	 * @param string $document_file Source path of the referencing document, for diagnostics.
	 * @return string The text with portable paths.
	 * @throws SourceException When a referenced font file is missing, not a font, or has an unusable name.
	 */
	public function to_portable( string $text, string $document_file ): string {
		foreach ( FontReferences::find_urls( $text, $this->fonts_url ) as $relative ) {
			$this->register( $relative, $document_file );
		}

		return FontReferences::to_portable( $text, $this->fonts_url );
	}

	/**
	 * Converts one font source, leaving an external URL alone.
	 *
	 * @param string $url           A font face `src`.
	 * @param string $document_file Source path of the referencing document, for diagnostics.
	 * @return string A portable path for a file in the fonts directory, otherwise the URL unchanged.
	 * @throws SourceException When a referenced font file is missing, not a font, or has an unusable name.
	 */
	public function portable_source( string $url, string $document_file ): string {
		$relative = FontReferences::relative_path( $url, $this->fonts_url );
		if ( null === $relative ) {
			return $url;
		}
		$this->register( $relative, $document_file );

		return FontReferences::PREFIX . $relative;
	}

	/**
	 * Counts the font files referenced so far.
	 *
	 * @return int Number of files.
	 */
	public function count(): int {
		return count( $this->paths );
	}

	/**
	 * Copies every referenced file into the snapshot.
	 *
	 * @param SourceWriter $writer Snapshot writer.
	 * @throws SourceException When a file cannot be copied or two files collide.
	 */
	public function write( SourceWriter $writer ): void {
		foreach ( array_keys( $this->paths ) as $relative ) {
			$writer->copy( FontReferences::PREFIX . $relative, $this->fonts_dir . '/' . $relative );
		}
	}

	/**
	 * Checks a referenced file and adds it to the files to export.
	 *
	 * @param string $relative      Path relative to the fonts directory.
	 * @param string $document_file Source path of the referencing document, for diagnostics.
	 * @throws SourceException With code `invalid_path`, `unsupported_file`, or `missing_reference`.
	 */
	private function register( string $relative, string $document_file ): void {
		// Rejects traversal such as `../` before the path touches the file system.
		SourcePath::assert_safe( FontReferences::PREFIX . $relative );
		if ( false === wp_check_filetype( $relative, \WP_Font_Utils::get_allowed_font_mime_types() )['type'] ) {
			throw SourceException::create(
				'unsupported_file',
				sprintf(
					/* translators: %s: font file path. */
					__( 'The font file "%s" is not a font type the Font Library supports (woff2, woff, ttf, or otf).', 'staticberg' ),
					$relative
				),
				$document_file
			);
		}
		if ( ! is_file( $this->fonts_dir . '/' . $relative ) ) {
			throw SourceException::create(
				'missing_reference',
				sprintf(
					/* translators: %s: font file path. */
					__( 'It references the font file "%s", which does not exist.', 'staticberg' ),
					$relative
				),
				$document_file
			);
		}
		$this->paths[ $relative ] = true;
	}
}
