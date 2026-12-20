<?php
/**
 * One Markdown documentation file.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Parses the frontmatter of a Markdown document and derives the page it becomes.
 */
final readonly class MarkdownDocument {
	/**
	 * Creates a document.
	 *
	 * @param string   $file      Source path such as `references/install.md`.
	 * @param string   $path      Page path such as `references/install`; an `index.md` takes its directory's path.
	 * @param string   $title     Title, or an empty string when the frontmatter has none.
	 * @param int|null $order     Position among sibling pages, or null to order by filename.
	 * @param string   $body      Markdown without frontmatter.
	 * @param string   $nav_label Label in the navigation menu, or an empty string to use the title.
	 * @param bool     $hidden    Whether the navigation menu leaves out this page and the pages below it.
	 */
	public function __construct(
		public string $file,
		public string $path,
		public string $title,
		public ?int $order,
		public string $body,
		public string $nav_label = '',
		public bool $hidden = false
	) {}

	/**
	 * Gets the text this page has in the navigation menu.
	 *
	 * @return string The `navLabel`, or else the title.
	 */
	public function label(): string {
		return '' === $this->nav_label ? $this->title : $this->nav_label;
	}

	/**
	 * Copies the document with the values that depend on its section and siblings.
	 *
	 * @param string $title     Page title.
	 * @param int    $order     Position among sibling pages.
	 * @param string $nav_label Menu label, or an empty string to use the title.
	 * @return self
	 */
	public function placed( string $title, int $order, string $nav_label ): self {
		return new self( $this->file, $this->path, $title, $order, $this->body, $nav_label, $this->hidden );
	}

	/**
	 * Parses a file.
	 *
	 * @param string $file     Source path ending in `.md`, used for the page path and diagnostics.
	 * @param string $contents Complete file contents.
	 * @return self
	 * @throws SourceException With code `invalid_path` for a name that cannot be a slug, or `invalid_file` for bad frontmatter.
	 */
	public static function parse( string $file, string $contents ): self {
		$segments = explode( '/', substr( $file, 0, -strlen( '.md' ) ) );
		foreach ( $segments as $segment ) {
			// The last three are WordPress URL endpoints below a page, so a page cannot take them.
			if ( ! DocsSections::is_slug( $segment ) || ctype_digit( $segment ) || in_array( $segment, array( 'feed', 'embed', 'page' ), true ) ) {
				throw SourceException::create(
					'invalid_path',
					sprintf(
						/* translators: %s: file or folder name. */
						__( '"%s" cannot be used in a page address. Rename it using lowercase letters, numbers, hyphens, and underscores; numbers alone and "feed", "embed", and "page" are reserved.', 'staticberg' ),
						$segment
					),
					$file
				);
			}
		}
		if ( count( $segments ) > 1 && 'index' === end( $segments ) ) {
			array_pop( $segments );
		}

		// Editors on Windows may save CRLF line endings, which mean the same thing in Markdown.
		$contents = str_replace( "\r\n", "\n", $contents );
		if ( ! preg_match( '/\A---\n(.*?\n)?---(?:\n|\z)(.*)\z/s', $contents, $matches ) ) {
			throw SourceException::create( 'invalid_file', __( 'The file must start with YAML frontmatter between "---" lines.', 'staticberg' ), $file );
		}

		try {
			$data = Yaml::parse( $matches[1], Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE ) ?? array();
		} catch ( ParseException $exception ) {
			throw SourceException::create( 'invalid_file', __( 'The frontmatter is not valid YAML.', 'staticberg' ), $file, $exception );
		}
		if ( ! is_array( $data ) || ( array() !== $data && array_is_list( $data ) ) ) {
			throw SourceException::create( 'invalid_file', __( 'The frontmatter must be a YAML mapping.', 'staticberg' ), $file );
		}
		SourceFields::assert_keys( $data, array( 'title', 'navLabel', 'order', 'visibility' ), $file );
		$visibility = SourceFields::string( $data, 'visibility', $file );
		if ( ! in_array( $visibility, array( '', 'visible', 'hidden' ), true ) ) {
			throw SourceException::create( 'invalid_file', __( 'The "visibility" must be "visible" or "hidden".', 'staticberg' ), $file );
		}

		return new self(
			$file,
			implode( '/', $segments ),
			SourceFields::string( $data, 'title', $file ),
			isset( $data['order'] ) ? SourceFields::int( $data, 'order', $file, 0 ) : null,
			$matches[2],
			SourceFields::string( $data, 'navLabel', $file ),
			'hidden' === $visibility
		);
	}
}
