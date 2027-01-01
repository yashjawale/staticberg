<?php
/**
 * One exported post, page, or custom post type item: YAML frontmatter plus untouched block markup.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Parses and serializes `content/posts/<slug>.html`, `content/pages/<path>.html`, and, for custom post types,
 * `content/types/<post type>/<path>.html`.
 *
 * File layout, which round-trips any body byte for byte:
 *
 *     ---
 *     <YAML frontmatter>
 *     ---
 *
 *     <block markup>
 *
 * The slug (or path) comes from the filename and published status is implied, so neither is
 * stored in the frontmatter. Dates are RFC 3339 strings and are normalized to UTC.
 */
final readonly class ContentDocument {
	/**
	 * Document type for posts.
	 *
	 * @var string
	 */
	public const POST = 'post';

	/**
	 * Document type for pages.
	 *
	 * @var string
	 */
	public const PAGE = 'page';

	/**
	 * Frontmatter keys in the order they are written; the parser rejects any other key.
	 *
	 * @var string[]
	 */
	private const KEYS = array( 'title', 'date', 'excerpt', 'categories', 'tags', 'template', 'featuredImage', 'menuOrder', 'sticky', 'format', 'terms', 'meta' );

	/**
	 * Post formats WordPress knows. `standard` is what a post without a format has.
	 *
	 * @var string[]
	 */
	private const FORMATS = array( 'standard', 'aside', 'audio', 'chat', 'gallery', 'image', 'link', 'quote', 'status', 'video' );

	/**
	 * Creates a document.
	 *
	 * @param string                  $type           {@see self::POST}, {@see self::PAGE}, or a custom post type name.
	 * @param string                  $path           Slug for posts, or the parent-qualified path such as `docs/install` for pages and hierarchical types.
	 * @param string                  $title          Title as stored by WordPress.
	 * @param string                  $date           Publish date as UTC `Y-m-d\TH:i:s\Z`.
	 * @param string                  $excerpt        Excerpt, or an empty string.
	 * @param string[]                $categories     Category slugs (not for pages).
	 * @param string[]                $tags           Tag slugs (not for pages).
	 * @param string                  $template       Template slug, or an empty string for the default.
	 * @param string                  $featured_image Portable media path such as `public/media/2026/10/photo.jpg`, or an empty string.
	 * @param int                     $menu_order     Menu order; zero is the default.
	 * @param string                  $content        Block markup body.
	 * @param bool                    $sticky         Whether the post is kept at the top of the posts page (posts only).
	 * @param string                  $format         Post format such as `aside`, or an empty string for the standard one (not for pages).
	 * @param array<string, string[]> $terms          Term slugs by custom taxonomy.
	 * @param array<string, mixed>    $meta           Custom field values by name, see {@see CustomFields}.
	 */
	public function __construct(
		public string $type,
		public string $path,
		public string $title,
		public string $date,
		public string $excerpt,
		public array $categories,
		public array $tags,
		public string $template,
		public string $featured_image,
		public int $menu_order,
		public string $content,
		public bool $sticky = false,
		public string $format = '',
		public array $terms = array(),
		public array $meta = array()
	) {}

	/**
	 * Gets the source file this document is stored in.
	 *
	 * @return string Relative path such as `content/posts/hello-world.html`.
	 */
	public function file_path(): string {
		return self::file_path_for( $this->type, $this->path );
	}

	/**
	 * Gets the source file for a document type and path.
	 *
	 * @param string $type {@see self::POST}, {@see self::PAGE}, or a custom post type name.
	 * @param string $path Slug or parent-qualified path.
	 * @return string Relative source path.
	 */
	public static function file_path_for( string $type, string $path ): string {
		$folder = array(
			self::POST => 'posts',
			self::PAGE => 'pages',
		)[ $type ] ?? 'types/' . $type;

		return 'content/' . $folder . '/' . $path . '.html';
	}

	/**
	 * Gets the slug WordPress stores for this document.
	 *
	 * @return string Last path segment.
	 */
	public function slug(): string {
		return basename( $this->path );
	}

	/**
	 * Gets the path of this item's parent, which has the same type.
	 *
	 * @return string Parent path, or an empty string for posts and top-level items.
	 */
	public function parent_path(): string {
		return self::POST !== $this->type && str_contains( $this->path, '/' ) ? dirname( $this->path ) : '';
	}

	/**
	 * Parses a source file.
	 *
	 * @param string $type {@see self::POST}, {@see self::PAGE}, or a custom post type name.
	 * @param string $path Slug or path derived from the filename.
	 * @param string $file Complete file contents.
	 * @return self
	 * @throws SourceException With code `invalid_file` when the file or its frontmatter is invalid.
	 */
	public static function parse( string $type, string $path, string $file ): self {
		$file_path = self::file_path_for( $type, $path );
		// Frontmatter is the first block fenced by `---` lines. The body keeps every byte after one blank separator line and before one final newline.
		if ( ! preg_match( '/\A---\n(.*?\n)---\n(.*)\z/s', $file, $matches ) ) {
			throw SourceException::create( 'invalid_file', __( 'The file must start with YAML frontmatter between "---" lines.', 'staticberg' ), $file_path );
		}

		try {
			$data = Yaml::parse( $matches[1], Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE );
		} catch ( ParseException $exception ) {
			throw SourceException::create( 'invalid_file', __( 'The frontmatter is not valid YAML.', 'staticberg' ), $file_path, $exception );
		}
		if ( ! is_array( $data ) || array_is_list( $data ) ) {
			throw SourceException::create( 'invalid_file', __( 'The frontmatter must be a YAML mapping.', 'staticberg' ), $file_path );
		}

		SourceFields::assert_keys( $data, self::KEYS, $file_path );
		// Untitled items are normal, for example in a type without a title field, so it may be empty but not left out.
		if ( ! isset( $data['title'] ) ) {
			throw SourceException::create( 'invalid_file', __( 'The "title" field is required; use an empty string for an untitled item.', 'staticberg' ), $file_path );
		}
		if ( self::PAGE === $type && ( isset( $data['categories'] ) || isset( $data['tags'] ) ) ) {
			throw SourceException::create( 'invalid_file', __( 'Pages cannot have categories or tags.', 'staticberg' ), $file_path );
		}
		if ( self::PAGE === $type && ( isset( $data['sticky'] ) || isset( $data['format'] ) ) ) {
			throw SourceException::create( 'invalid_file', __( 'Pages cannot be sticky or have a post format.', 'staticberg' ), $file_path );
		}
		// WordPress keeps only posts at the top of a listing.
		if ( self::POST !== $type && isset( $data['sticky'] ) ) {
			throw SourceException::create( 'invalid_file', __( 'Only posts can be sticky.', 'staticberg' ), $file_path );
		}
		$format = SourceFields::string( $data, 'format', $file_path );
		if ( '' !== $format && ! in_array( $format, self::FORMATS, true ) ) {
			/* translators: %s: comma-separated list of post formats. */
			throw SourceException::create( 'invalid_file', sprintf( __( 'The "format" must be one of: %s.', 'staticberg' ), implode( ', ', self::FORMATS ) ), $file_path );
		}

		$body = $matches[2];
		$body = str_starts_with( $body, "\n" ) ? substr( $body, 1 ) : $body;
		$body = str_ends_with( $body, "\n" ) ? substr( $body, 0, -1 ) : $body;

		return new self(
			$type,
			$path,
			SourceFields::string( $data, 'title', $file_path ),
			self::normalize_date( $data['date'] ?? null, $file_path ),
			SourceFields::string( $data, 'excerpt', $file_path ),
			SourceFields::string_list( $data, 'categories', $file_path ),
			SourceFields::string_list( $data, 'tags', $file_path ),
			SourceFields::string( $data, 'template', $file_path ),
			SourceFields::string( $data, 'featuredImage', $file_path ),
			SourceFields::int( $data, 'menuOrder', $file_path, 0 ),
			$body,
			SourceFields::bool( $data, 'sticky', $file_path ),
			'standard' === $format ? '' : $format,
			SourceFields::term_lists( $data, 'terms', $file_path ),
			SourceFields::values( $data, 'meta', $file_path )
		);
	}

	/**
	 * Serializes the document as a source file.
	 *
	 * @return string Complete file contents ending in a newline.
	 */
	public function serialize(): string {
		$frontmatter = array(
			'title'         => $this->title,
			'date'          => $this->date,
			'excerpt'       => $this->excerpt,
			'categories'    => $this->categories,
			'tags'          => $this->tags,
			'template'      => $this->template,
			'featuredImage' => $this->featured_image,
			'menuOrder'     => $this->menu_order,
			'sticky'        => $this->sticky,
			'format'        => $this->format,
			'terms'         => $this->terms,
		);
		// Empty optional values are omitted so unchanged defaults never show up in diffs. The title is required, even when empty.
		$frontmatter = array_filter( $frontmatter, static fn( mixed $value, string $key ): bool => 'title' === $key || ( array() !== $value && '' !== $value && 0 !== $value && false !== $value ), ARRAY_FILTER_USE_BOTH );
		// Inline level 1 keeps lists on one line; the literal-block flag keeps multi-line excerpts readable.
		$yaml = Yaml::dump( $frontmatter, 1, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK );
		// Dumped apart, one level deeper, so that each custom field has its own line.
		if ( array() !== $this->meta ) {
			$yaml .= Yaml::dump( array( 'meta' => $this->meta ), 2, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK );
		}

		return "---\n" . $yaml . "---\n\n" . $this->content . "\n";
	}

	/**
	 * Normalizes a quoted RFC 3339 timestamp to UTC.
	 *
	 * YAML turns an unquoted timestamp into an integer, which would hide its timezone, so only strings are accepted.
	 *
	 * @param mixed  $value     Raw frontmatter value.
	 * @param string $file_path Source path for diagnostics.
	 * @return string UTC timestamp as `Y-m-d\TH:i:s\Z`.
	 * @throws SourceException With code `invalid_file` when the value is not a valid timestamp with a timezone.
	 */
	private static function normalize_date( mixed $value, string $file_path ): string {
		$date   = is_string( $value ) ? \DateTimeImmutable::createFromFormat( \DateTimeInterface::RFC3339, $value ) : false;
		$errors = \DateTimeImmutable::getLastErrors();
		// A warning count catches calendar overflow such as February 30th, which PHP otherwise rolls forward.
		if ( false === $date || ( false !== $errors && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) ) {
			throw SourceException::create( 'invalid_file', __( 'The "date" must be a quoted RFC 3339 timestamp with a timezone, such as "2026-10-18T10:00:00Z".', 'staticberg' ), $file_path );
		}

		return $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
	}
}
