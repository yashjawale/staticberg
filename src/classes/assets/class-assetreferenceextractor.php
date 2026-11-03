<?php
/**
 * Extracts asset URLs from rendered HTML.
 *
 * @package Staticberg
 */

namespace Staticberg\Assets;

use Staticberg\Build\RenderException;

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

		$previous = libxml_use_internal_errors( true );
		$document = new \DOMDocument( '1.0', 'UTF-8' );
		$loaded   = $document->loadHTML( $html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $loaded ) {
			throw new RenderException( 'The rendered HTML could not be parsed for assets.', 9 );
		}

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
			if ( 'a' === $tag && $element->hasAttribute( 'download' ) && $element->hasAttribute( 'href' ) ) {
				$assets[] = $element->getAttribute( 'href' );
			}
			if ( 'link' === $tag && $element->hasAttribute( 'href' ) ) {
				// rel is a whitespace-separated token list, not a single attribute value.
				$relations = preg_split( '/\s+/', strtolower( $element->getAttribute( 'rel' ) ) );
				if ( ! is_array( $relations ) ) {
					$relations = array();
				}
				if ( array_intersect( $relations, array( 'stylesheet', 'icon', 'manifest', 'preload', 'modulepreload', 'apple-touch-icon', 'mask-icon', 'fluid-icon' ) ) ) {
					$assets[] = $element->getAttribute( 'href' );
				}
			}
			if ( 'meta' === $tag && $element->hasAttribute( 'content' ) ) {
				$name = $element->getAttribute( 'property' );
				if ( '' === $name ) {
					$name = $element->getAttribute( 'name' );
				}
				$name = strtolower( $name );
				if ( in_array( $name, array( 'og:image', 'og:image:url', 'og:image:secure_url', 'twitter:image', 'twitter:image:src' ), true ) ) {
					$assets[] = $element->getAttribute( 'content' );
				}
			}
			if ( $element->hasAttribute( 'poster' ) ) {
				$assets[] = $element->getAttribute( 'poster' );
			}
			foreach ( array( 'srcset', 'imagesrcset' ) as $srcset_attribute ) {
				// A data URL contains a comma, so splitting its candidate list would create false asset URLs.
				if ( $element->hasAttribute( $srcset_attribute ) && ! preg_match( '/(?:^|,)\s*data:/i', $element->getAttribute( $srcset_attribute ) ) ) {
					// Split srcset candidates and then separate each URL from its optional descriptor.
					foreach ( explode( ',', $element->getAttribute( $srcset_attribute ) ) as $candidate ) {
						$parts = preg_split( '/\s+/', trim( $candidate ), 2 );
						if ( ! empty( $parts[0] ) ) {
							$assets[] = $parts[0];
						}
					}
				}
			}
			if ( in_array( $tag, array( 'script', 'style' ), true ) ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement exposes the native textContent property in camelCase.
				$inline_content = $element->textContent;
				// Inline scripts/styles may embed upload or core asset URLs outside HTML attributes.
				preg_match_all( '#https?://[^/\s"\']+/(?:wp-content|wp-includes)/[^\s"\']+#', $inline_content, $inline_urls );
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
	 * Extracts asset URLs embedded in XML feed content fields.
	 *
	 * @param string $xml Rendered XML feed.
	 * @return string[] URLs referenced by embedded feed HTML.
	 * @throws RenderException When the XML cannot be parsed.
	 */
	public function extract_xml( string $xml ): array {
		$previous = libxml_use_internal_errors( true );
		$document = new \DOMDocument( '1.0', 'UTF-8' );
		$loaded   = $document->loadXML( $xml, LIBXML_NONET | LIBXML_NOBLANKS );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $loaded ) {
			throw new RenderException( 'The rendered XML feed could not be parsed for assets.', 32 );
		}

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
