<?php
/**
 * Checks a finished static build for broken links, missing assets, and leftover authoring URLs.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Source\SourceException;
use Staticberg\Source\SourceFilesystem;

/**
 * Re-reads the files a build wrote, the way a static host and a browser would, and reports what would not resolve.
 *
 * It needs no WordPress, so a build can be validated anywhere its output directory is available. Findings use stable
 * codes; a caller turns them into translated, actionable messages.
 *
 * Finding codes: `missing_page` (a required file is absent), `invalid_xml`, `broken_link`, `missing_asset`,
 * `outside_base_path` (a root-relative URL that escapes the project prefix), and `authoring_url_present`.
 */
final class OutputValidator {
	/**
	 * Output files that may hold a URL. Others, such as images and fonts, are skipped because they are binary.
	 */
	private const TEXT_EXTENSIONS = array( 'html', 'htm', 'xml', 'xsl', 'css', 'js', 'json', 'txt', 'svg', 'webmanifest' );

	/**
	 * `<link rel>` values that name another page rather than an asset, so the target must be an exported route.
	 */
	private const PAGE_RELATIONS = array( 'canonical', 'alternate', 'next', 'prev', 'shortlink' );

	/**
	 * Path prefix of the destination without a trailing slash, such as `/project`; empty at the root.
	 *
	 * @var string
	 */
	private string $base_path = '';

	/**
	 * Lowercase destination authority, such as `example.org:8080`.
	 *
	 * @var string
	 */
	private string $authority = '';

	/**
	 * Exported files by relative path, for existence checks without touching the disk once per reference.
	 *
	 * @var array<string, string>
	 */
	private array $files = array();

	/**
	 * Authoring URLs that can be told apart from the destination.
	 *
	 * @var string[]
	 */
	private array $authoring_urls = array();

	/**
	 * Validates a completed output directory.
	 *
	 * @param string   $output_dir      Directory a build produced.
	 * @param string   $destination_url Public URL the site is built for, optionally with a project path prefix.
	 * @param string[] $authoring_urls  URLs of the authoring site that must not appear in the output.
	 * @return list<array{code: string, path: string, target: string}> Findings, in a stable order; empty when the output is sound.
	 * @throws RenderException With `invalid_destination_url` or `invalid_output_path` when the inputs cannot be checked at all.
	 */
	public function validate( string $output_dir, string $destination_url, array $authoring_urls = array() ): array {
		$paths    = $this->prepare( $output_dir, $destination_url, $authoring_urls );
		$findings = $this->find_missing_pages();
		foreach ( $paths as $path ) {
			array_push( $findings, ...$this->validate_file( $path ) );
		}

		return $findings;
	}

	/**
	 * Reads the output's file list, so its files can be checked a few at a time with {@see self::validate_file()}.
	 *
	 * @param string   $output_dir      Directory a build produced.
	 * @param string   $destination_url Public URL the site is built for, optionally with a project path prefix.
	 * @param string[] $authoring_urls  URLs of the authoring site that must not appear in the output.
	 * @return list<string> Relative paths of every output file, in a stable order.
	 * @throws RenderException With `invalid_destination_url` or `invalid_output_path` when the inputs cannot be checked at all.
	 */
	public function prepare( string $output_dir, string $destination_url, array $authoring_urls = array() ): array {
		$destination = UrlParser::parse( $destination_url );
		if ( ! is_array( $destination ) || empty( $destination['host'] ) ) {
			throw new RenderException( 'invalid_destination_url', 'The destination URL must be an absolute URL.' );
		}
		if ( ! is_dir( $output_dir ) ) {
			throw new RenderException( 'invalid_output_path', 'The output directory to validate does not exist.' );
		}
		try {
			$this->files = SourceFilesystem::list_files( $output_dir );
		} catch ( SourceException $exception ) {
			// A symlink in the output could serve files from outside it, so it is a build defect, not something to skip.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text CLI diagnostic; the admin never renders exception text.
			throw new RenderException( 'invalid_output_path', $exception->getMessage(), $exception );
		}
		$this->base_path      = rtrim( $destination['path'] ?? '', '/' );
		$this->authority      = strtolower( UrlParser::authority( $destination ) );
		$this->authoring_urls = $this->get_distinguishable_urls( $authoring_urls, $destination_url );

		return array_map( 'strval', array_keys( $this->files ) );
	}

	/**
	 * Reports required files the output does not have. Needs {@see self::prepare()}.
	 *
	 * @return list<array{code: string, path: string, target: string}> Findings.
	 */
	public function find_missing_pages(): array {
		$findings = array();
		foreach ( array( 'index.html', '404.html' ) as $required ) {
			if ( ! isset( $this->files[ $required ] ) ) {
				$findings[] = $this->finding( 'missing_page', $required );
			}
		}

		return $findings;
	}

	/**
	 * Checks one output file. Needs {@see self::prepare()}.
	 *
	 * @param string $path Relative path from {@see self::prepare()}.
	 * @return list<array{code: string, path: string, target: string}> Findings; a binary or unknown file has none.
	 */
	public function validate_file( string $path ): array {
		$extension = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		if ( ! isset( $this->files[ $path ] ) || ! in_array( $extension, self::TEXT_EXTENSIONS, true ) ) {
			return array();
		}
		$contents = SourceFilesystem::read_file( $this->files[ $path ] );
		$findings = $this->find_authoring_urls( $path, $contents, $this->authoring_urls );

		// The page URL is what relative references resolve against; a directory index is addressed by its folder.
		$page_path = $this->base_path . '/' . ( 'index.html' === basename( $path ) ? substr( $path, 0, -strlen( 'index.html' ) ) : $path );
		if ( in_array( $extension, array( 'html', 'htm' ), true ) ) {
			array_push( $findings, ...$this->check_html( $path, $page_path, $contents ) );
		} elseif ( 'xml' === $extension ) {
			array_push( $findings, ...$this->check_xml( $path, $page_path, $contents ) );
		} elseif ( 'css' === $extension ) {
			foreach ( ( new CssReferenceExtractor() )->extract( $contents ) as $reference ) {
				array_push( $findings, ...$this->check_reference( $path, $page_path, $reference, 'missing_asset' ) );
			}
		}

		return $findings;
	}

	/**
	 * Lists the authoring site's URLs: its own origin and the endpoint the renderer fetches from.
	 *
	 * @param string[] $urls Such as the home URL and the request URL.
	 * @return string[] Origins, which may repeat.
	 */
	public static function origins( array $urls ): array {
		$origins = array();
		foreach ( $urls as $url ) {
			$parts = UrlParser::parse( $url );
			if ( is_array( $parts ) && ! empty( $parts['host'] ) ) {
				$origins[] = UrlParser::origin( $parts, 'http' );
			}
		}

		return $origins;
	}

	/**
	 * Checks the links and asset references of one HTML file.
	 *
	 * @param string $path      Output path of the file.
	 * @param string $page_path URL path the file is served at.
	 * @param string $html      File contents.
	 * @return list<array{code: string, path: string, target: string}> Findings.
	 */
	private function check_html( string $path, string $page_path, string $html ): array {
		$document = Markup::load_html( $html );
		if ( null === $document ) {
			return array( $this->finding( 'invalid_html', $path ) );
		}

		$findings = array();
		foreach ( $document->getElementsByTagName( '*' ) as $element ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement exposes the native tagName property in camelCase.
			$tag = strtolower( $element->tagName );
			if ( in_array( $tag, array( 'a', 'area' ), true ) && $element->hasAttribute( 'href' ) ) {
				array_push( $findings, ...$this->check_reference( $path, $page_path, $element->getAttribute( 'href' ), 'broken_link' ) );
			}
			if ( 'link' === $tag && $this->is_page_link( $element ) ) {
				array_push( $findings, ...$this->check_reference( $path, $page_path, $element->getAttribute( 'href' ), 'broken_link' ) );
			}
		}
		// Asset discovery is shared with the build, so what the collector copies and what is validated cannot drift apart.
		foreach ( ( new AssetReferenceExtractor() )->extract_from_document( $document ) as $reference ) {
			array_push( $findings, ...$this->check_reference( $path, $page_path, $reference, 'missing_asset' ) );
		}

		return $findings;
	}

	/**
	 * Tells whether a `<link>` names another page or feed that must be exported.
	 *
	 * WordPress also advertises its REST API and oEmbed endpoints as alternates in every head. They are not
	 * exported and a visitor never follows them, so they are not treated as links.
	 *
	 * @param \DOMElement $link A `<link>` element.
	 * @return bool Whether its target is checked as a link.
	 */
	private function is_page_link( \DOMElement $link ): bool {
		if ( ! $link->hasAttribute( 'href' ) || array() === array_intersect( (array) preg_split( '/\s+/', strtolower( $link->getAttribute( 'rel' ) ) ), self::PAGE_RELATIONS ) ) {
			return false;
		}
		$type = strtolower( $link->getAttribute( 'type' ) );

		return ! str_contains( $type, 'json' ) && ! str_contains( $type, 'oembed' );
	}

	/**
	 * Checks that a feed or sitemap is well formed and points only at exported files.
	 *
	 * @param string $path      Output path of the file.
	 * @param string $page_path URL path the file is served at.
	 * @param string $xml       File contents.
	 * @return list<array{code: string, path: string, target: string}> Findings.
	 */
	private function check_xml( string $path, string $page_path, string $xml ): array {
		$document = Markup::load_xml( $xml );
		if ( null === $document ) {
			return array( $this->finding( 'invalid_xml', $path ) );
		}

		$findings = array();
		foreach ( $document->getElementsByTagName( '*' ) as $element ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native localName property in camelCase.
			$name = strtolower( $element->localName );
			if ( 'loc' === $name ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native textContent property in camelCase.
				$reference = $element->textContent;
			} elseif ( 'link' === $name ) {
				// Atom links such as `rel="replies"` point at comment feeds, which are outside the exported site.
				if ( ! in_array( strtolower( $element->getAttribute( 'rel' ) ), array( '', 'alternate', 'self', 'next', 'previous', 'first', 'last' ), true ) ) {
					continue;
				}
				// RSS puts the URL in the element text; Atom puts it in `href`.
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native textContent property in camelCase.
				$reference = $element->hasAttribute( 'href' ) ? $element->getAttribute( 'href' ) : $element->textContent;
			} else {
				continue;
			}
			array_push( $findings, ...$this->check_reference( $path, $page_path, trim( $reference ), 'broken_link' ) );
		}

		return $findings;
	}

	/**
	 * Checks one reference found in a file.
	 *
	 * Only references that stay on the destination are checked: external URLs are never fetched or judged, and
	 * non-navigational schemes such as `mailto:` are ignored.
	 *
	 * @param string $path      Output path of the file that holds the reference.
	 * @param string $page_path URL path the file is served at, which relative references resolve against.
	 * @param string $reference The URL as written.
	 * @param string $code      Finding code to report when it does not resolve.
	 * @return list<array{code: string, path: string, target: string}> Zero or one finding.
	 */
	private function check_reference( string $path, string $page_path, string $reference, string $code ): array {
		$reference = trim( $reference );
		// A scheme other than http(s) (mailto:, tel:, data:, javascript:) never names an exported file.
		if ( '' === $reference || str_starts_with( $reference, '#' ) || ( preg_match( '#^[a-z][a-z0-9+.-]*:#i', $reference ) && ! preg_match( '#^https?:#i', $reference ) ) ) {
			return array();
		}

		$parts = UrlParser::parse( str_starts_with( $reference, '//' ) ? 'https:' . $reference : $reference );
		if ( ! is_array( $parts ) ) {
			return array( $this->finding( $code, $path, $reference ) );
		}
		$has_host = isset( $parts['host'] );
		if ( $has_host && strtolower( UrlParser::authority( $parts ) ) !== $this->authority ) {
			return array();
		}

		$reference_path = $parts['path'] ?? '';
		$target         = $has_host || str_starts_with( $reference_path, '/' )
			? ( '' === $reference_path ? '/' : $reference_path )
			: UrlParser::resolve_path( $reference_path, $page_path );
		if ( '' !== $this->base_path && $target !== $this->base_path && ! str_starts_with( $target, $this->base_path . '/' ) ) {
			// A full URL elsewhere on the same host may be intentional; a root-relative one is the classic unrewritten link.
			return $has_host ? array() : array( $this->finding( 'outside_base_path', $path, $reference ) );
		}

		return $this->is_exported( rawurldecode( substr( $target, strlen( $this->base_path ) ) ) ) ? array() : array( $this->finding( $code, $path, $reference ) );
	}

	/**
	 * Tells whether a static host would answer a path with an exported file.
	 *
	 * @param string $target Path below the destination, beginning with `/` or empty.
	 * @return bool Whether the file exists.
	 */
	private function is_exported( string $target ): bool {
		$relative = ltrim( $target, '/' );
		if ( '' === $relative || str_ends_with( $relative, '/' ) ) {
			return isset( $this->files[ $relative . 'index.html' ] );
		}

		// Hosts such as GitHub Pages redirect `/blog` to `/blog/`, so a directory index satisfies a link without the slash.
		return isset( $this->files[ $relative ] ) || isset( $this->files[ $relative . '/index.html' ] );
	}

	/**
	 * Keeps the authoring URLs that can be told apart from the destination.
	 *
	 * @param string[] $authoring_urls  Authoring-site URLs.
	 * @param string   $destination_url Public destination URL.
	 * @return string[] URLs without trailing slashes, each once. One that is, or contains, the destination is dropped because it cannot be told apart from a correct link.
	 */
	private function get_distinguishable_urls( array $authoring_urls, string $destination_url ): array {
		$urls = array_unique( array_map( static fn( string $url ): string => rtrim( $url, '/' ), $authoring_urls ) );

		return array_values(
			array_filter(
				$urls,
				static fn( string $url ): bool => '' !== $url && ! str_starts_with( $destination_url, $url ) && ! str_starts_with( $url, rtrim( $destination_url, '/' ) )
			)
		);
	}

	/**
	 * Finds authoring-site URLs that survived into a text file.
	 *
	 * @param string   $path           Output path of the file.
	 * @param string   $contents       File contents.
	 * @param string[] $authoring_urls URLs from {@see self::get_distinguishable_urls()}.
	 * @return list<array{code: string, path: string, target: string}> Findings, one per distinct URL.
	 */
	private function find_authoring_urls( string $path, string $contents, array $authoring_urls ): array {
		$findings = array();
		foreach ( $authoring_urls as $authoring_url ) {
			// JSON in inline scripts escapes slashes, so look for both spellings.
			if ( str_contains( $contents, $authoring_url ) || str_contains( $contents, str_replace( '/', '\/', $authoring_url ) ) ) {
				$findings[] = $this->finding( 'authoring_url_present', $path, $authoring_url );
			}
		}

		return $findings;
	}

	/**
	 * Builds a finding.
	 *
	 * @param string $code   Stable finding code.
	 * @param string $path   Output file the problem is in.
	 * @param string $target The offending URL or value, when there is one.
	 * @return array{code: string, path: string, target: string} Finding.
	 */
	private function finding( string $code, string $path, string $target = '' ): array {
		return array(
			'code'   => $code,
			'path'   => $path,
			'target' => $target,
		);
	}
}
