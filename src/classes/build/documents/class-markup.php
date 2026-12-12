<?php
/**
 * Loads rendered HTML and XML into DOM documents, and reads the markup conventions shared by asset discovery and URL rewriting.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Parses rendered markup with network access disabled and libxml warnings kept out of PHP's error log.
 */
final class Markup {
	/**
	 * Social-card `<meta>` names whose `content` is an image URL.
	 */
	private const IMAGE_METADATA_NAMES = array( 'og:image', 'og:image:url', 'og:image:secure_url', 'twitter:image', 'twitter:image:src' );

	/**
	 * Parses an HTML document or fragment; malformed but recoverable markup is accepted, as browsers would.
	 *
	 * @param string $html Rendered HTML.
	 * @return \DOMDocument|null Parsed document, or null when libxml cannot load it at all.
	 */
	public static function load_html( string $html ): ?\DOMDocument {
		return self::load( static fn( \DOMDocument $document ): bool => $document->loadHTML( $html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR ) );
	}

	/**
	 * Parses a well-formed XML document such as a feed or sitemap.
	 *
	 * @param string $xml Rendered XML.
	 * @return \DOMDocument|null Parsed document, or null when the XML is not well formed.
	 */
	public static function load_xml( string $xml ): ?\DOMDocument {
		return self::load( static fn( \DOMDocument $document ): bool => $document->loadXML( $xml, LIBXML_NONET | LIBXML_NOBLANKS ) );
	}

	/**
	 * Runs a loader with libxml errors captured, then restores the caller's libxml error mode.
	 *
	 * @param \Closure $load Receives an empty document and returns whether loading succeeded.
	 * @return \DOMDocument|null Loaded document, or null on failure.
	 */
	private static function load( \Closure $load ): ?\DOMDocument {
		$previous = libxml_use_internal_errors( true );
		$document = new \DOMDocument( '1.0', 'UTF-8' );
		try {
			$loaded = $load( $document );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}

		return $loaded ? $document : null;
	}

	/**
	 * Tells whether a `<meta>` element carries an image URL in its `content` attribute.
	 *
	 * @param \DOMElement $meta A `<meta>` element.
	 * @return bool True for Open Graph and Twitter card image metadata.
	 */
	public static function is_image_metadata( \DOMElement $meta ): bool {
		if ( ! $meta->hasAttribute( 'content' ) ) {
			return false;
		}

		// Open Graph uses `property`; Twitter cards use `name`.
		$name = $meta->getAttribute( 'property' );
		if ( '' === $name ) {
			$name = $meta->getAttribute( 'name' );
		}

		return in_array( strtolower( $name ), self::IMAGE_METADATA_NAMES, true );
	}

	/**
	 * Splits a `srcset` attribute into its candidates.
	 *
	 * @param string $srcset Attribute value.
	 * @return list<array{url: string, descriptor: string}>|null Candidates, or null when the value holds a data URL, whose comma would make splitting create false candidates.
	 */
	public static function parse_srcset( string $srcset ): ?array {
		if ( preg_match( '/(?:^|,)\s*data:/i', $srcset ) ) {
			return null;
		}

		$candidates = array();
		foreach ( explode( ',', $srcset ) as $candidate ) {
			$parts = preg_split( '/\s+/', trim( $candidate ), 2 );
			if ( empty( $parts[0] ) ) {
				continue;
			}
			$candidates[] = array(
				'url'        => $parts[0],
				'descriptor' => $parts[1] ?? '',
			);
		}

		return $candidates;
	}
}
