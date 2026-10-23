<?php
/**
 * Filters WordPress sitemap indexes to exported post and page sitemaps.
 *
 * @package Staticberg
 */

namespace Staticberg;

/**
 * Keeps sitemap entries aligned with the routes supported by the exporter.
 */
final class SitemapIndexProcessor {
	/**
	 * Removes unsupported child sitemaps and returns supported sitemap URLs.
	 *
	 * @param string $xml WordPress-generated sitemap index.
	 * @return array{xml: string, urls: string[]} Filtered index and child sitemap URLs.
	 * @throws RenderException When the sitemap index cannot be parsed.
	 */
	public function process( string $xml ): array {
		$previous = libxml_use_internal_errors( true );
		$document = new \DOMDocument( '1.0', 'UTF-8' );
		$loaded   = $document->loadXML( $xml, LIBXML_NONET | LIBXML_NOBLANKS );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $loaded ) {
			throw new RenderException( 'The sitemap index could not be parsed.', 29 );
		}

		$urls  = array();
		$xpath = new \DOMXPath( $document );
		// Match by local name so the filter works regardless of sitemap namespace prefixes.
		foreach ( $xpath->query( '//*[local-name()="sitemap"]' ) as $sitemap ) {
			$location = $xpath->query( './*[local-name()="loc"]', $sitemap )->item( 0 );
			if ( ! $location instanceof \DOMNode ) {
				continue;
			}
			// DOMNode exposes this native property in camelCase.
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native textContent property in camelCase.
			$url  = $location->textContent;
			$path = (string) $this->get_path( $url );
			// Only page/post sitemaps have routes in this exporter; archive maps would point to missing output.
			if ( preg_match( '#/wp-sitemap-posts-(post|page)-[0-9]+\.xml$#', $path ) ) {
				$urls[] = $url;
				continue;
			}
			// DOMNode exposes the native parentNode property in camelCase.
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native parentNode property in camelCase.
			$sitemap->parentNode->removeChild( $sitemap );
		}

		return array(
			'xml'  => (string) $document->saveXML(),
			'urls' => $urls,
		);
	}

	/**
	 * Gets a URL path in WordPress or standalone unit-test contexts.
	 *
	 * @param string $url Sitemap URL.
	 * @return string Parsed path, or an empty string when unavailable.
	 */
	private function get_path( string $url ): string {
		if ( function_exists( 'wp_parse_url' ) ) {
			return (string) wp_parse_url( $url, PHP_URL_PATH );
		}

		// The native parser keeps this document processor testable without WordPress.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The native parser supports standalone unit tests.
		return (string) parse_url( $url, PHP_URL_PATH );
	}
}
