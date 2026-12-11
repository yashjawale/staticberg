<?php
/**
 * Loads rendered HTML and XML into DOM documents.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Parses rendered markup with network access disabled and libxml warnings kept out of PHP's error log.
 */
final class Markup {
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
}
