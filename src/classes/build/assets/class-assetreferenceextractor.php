<?php
/**
 * Extracts asset URLs from rendered HTML.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Finds local asset references in page markup and metadata.
 */
final class AssetReferenceExtractor {
	/**
	 * Extracts URLs from asset-bearing elements, metadata, and inline code.
	 *
	 * @param string $html Rendered page markup.
	 * @return string[] URLs referenced by asset-bearing markup.
	 * @throws RenderException When the HTML cannot be parsed.
	 */
	public function extract( string $html ): array {
		if ( '' === trim( $html ) ) {
			return array();
		}

		return $this->extract_from_document( Markup::load_html( $html ) ?? throw new RenderException( 'invalid_html', 'The rendered HTML could not be parsed for assets.' ) );
	}

	/**
	 * Extracts the same URLs from a page that is already parsed, so a caller that also reads its links parses it once.
	 *
	 * @param \DOMDocument $document Parsed page.
	 * @return string[] URLs referenced by asset-bearing markup.
	 */
	public function extract_from_document( \DOMDocument $document ): array {
		$assets = array();
		foreach ( $document->getElementsByTagName( '*' ) as $element ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement exposes the native tagName property in camelCase.
			$tag = strtolower( $element->tagName );
			if ( in_array( $tag, array( 'img', 'script', 'source', 'video', 'audio', 'track', 'input', 'iframe', 'embed' ), true ) && $element->hasAttribute( 'src' ) ) {
				$assets[] = $element->getAttribute( 'src' );
			}
			if ( 'object' === $tag && $element->hasAttribute( 'data' ) ) {
				$assets[] = $element->getAttribute( 'data' );
			}
			if ( in_array( $tag, array( 'a', 'area' ), true ) && $element->hasAttribute( 'href' ) && ( $element->hasAttribute( 'download' ) || $this->is_file_link( $element->getAttribute( 'href' ) ) ) ) {
				$assets[] = $element->getAttribute( 'href' );
			}
			if ( 'link' === $tag && $element->hasAttribute( 'href' ) ) {
				$relations = preg_split( '/\s+/', strtolower( $element->getAttribute( 'rel' ) ) );
				if ( ! is_array( $relations ) ) {
					$relations = array();
				}
				if ( array_intersect( $relations, array( 'stylesheet', 'icon', 'manifest', 'preload', 'modulepreload', 'apple-touch-icon', 'mask-icon', 'fluid-icon' ) ) ) {
					$assets[] = $element->getAttribute( 'href' );
				}
			}
			if ( 'meta' === $tag && Markup::is_image_metadata( $element ) ) {
				$assets[] = $element->getAttribute( 'content' );
			}
			if ( $element->hasAttribute( 'poster' ) ) {
				$assets[] = $element->getAttribute( 'poster' );
			}
			foreach ( array( 'srcset', 'imagesrcset' ) as $srcset_attribute ) {
				if ( $element->hasAttribute( $srcset_attribute ) ) {
					foreach ( Markup::parse_srcset( $element->getAttribute( $srcset_attribute ) ) ?? array() as $candidate ) {
						$assets[] = $candidate['url'];
					}
				}
			}
			if ( in_array( $tag, array( 'script', 'style' ), true ) ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement exposes the native textContent property in camelCase.
				$inline_content = $element->textContent;
				// Parentheses and semicolons end a URL, so `url(https://site/wp-content/a.png);` in custom CSS is not read as `a.png);`.
				preg_match_all( '#https?://[^/\s"\']+/(?:wp-content|wp-includes)/[^\s"\'();]+#', $inline_content, $inline_urls );
				$assets = array_merge( $assets, $inline_urls[0] );
				if ( 'style' === $tag ) {
					$assets = array_merge( $assets, ( new CssReferenceExtractor() )->extract( $inline_content ) );
				}
			}
			if ( $element->hasAttribute( 'style' ) ) {
				$assets = array_merge( $assets, ( new CssReferenceExtractor() )->extract( $element->getAttribute( 'style' ) ) );
			}
		}

		return array_values( array_unique( $assets ) );
	}

	/**
	 * Tells whether a plain link leads to a file WordPress serves from disk, such as an uploaded PDF or a full-size image.
	 *
	 * Pages are exported as routes, so only addresses under `wp-content` or `wp-includes` that name a file count.
	 * PHP files are left out: fetching one would run it rather than copy it.
	 *
	 * @param string $href Address as written in the link.
	 * @return bool Whether the target has to be copied like any other asset.
	 */
	private function is_file_link( string $href ): bool {
		$path = (string) ( UrlParser::parse( $href )['path'] ?? '' );

		return 1 === preg_match( '#(?:^|/)wp-(?:content|includes)/(?:[^/]*/)*[^/]*\.(?!(?:php\d?|phtml|phar)$)[a-z0-9]+$#i', $path );
	}

	/**
	 * Extracts file URLs that scripts and styles may load at runtime, such as those in a JSON settings blob.
	 *
	 * These are guesses from code text, so a caller treats them as optional. Unlike {@see self::extract()}, this reads
	 * JSON-escaped URLs and WordPress installed in a subdirectory. Only URLs that name a file are returned: settings
	 * also hold directory prefixes, which cannot be fetched.
	 *
	 * @param \DOMDocument $document Parsed page.
	 * @return string[] Absolute URLs with unescaped slashes.
	 */
	public function extract_code_urls( \DOMDocument $document ): array {
		$urls = array();
		foreach ( $document->getElementsByTagName( '*' ) as $element ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement exposes the native tagName property in camelCase.
			if ( ! in_array( strtolower( $element->tagName ), array( 'script', 'style' ), true ) ) {
				continue;
			}
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement exposes the native textContent property in camelCase.
			$code = (string) preg_replace( '#\\\\+/#', '/', $element->textContent );
			preg_match_all(
				'#https?://[^/\s"\'<>()]+/(?:[^/\s"\'<>()?\#;,\\\\`]+/)*?(?:wp-content|wp-includes)/[^\s"\'<>()?\#;,\\\\`]*\.(?:js|mjs|css|json|wasm|svg|png|jpe?g|gif|webp|avif|woff2?|ttf)(?=$|[\s"\'<>();,\\\\`&\#]|\?)(?:\?[^\s"\'<>();,\\\\`]*)?#i',
				$code,
				$matches
			);
			array_push( $urls, ...$matches[0] );
		}

		return array_values( array_unique( $urls ) );
	}

	/**
	 * Extracts asset URLs embedded in XML feed content fields.
	 *
	 * @param string $xml Rendered XML feed.
	 * @return string[] URLs referenced by embedded feed HTML.
	 * @throws RenderException When the XML cannot be parsed.
	 */
	public function extract_xml( string $xml ): array {
		$document = Markup::load_xml( $xml ) ?? throw new RenderException( 'invalid_xml', 'The rendered XML feed could not be parsed for assets.' );

		$assets = array();
		$xpath  = new \DOMXPath( $document );
		// Feed content is HTML nested in namespaced XML fields, so select by local name and parse each fragment as HTML.
		foreach ( $xpath->query( '//*[local-name()="encoded" or local-name()="description" or local-name()="summary" or local-name()="content"]' ) as $content ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native textContent property in camelCase.
			$assets = array_merge( $assets, $this->extract( $content->textContent ) );
		}

		return array_values( array_unique( $assets ) );
	}
}
