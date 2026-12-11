<?php
/**
 * Filters WordPress sitemap indexes to exported post and page sitemaps.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Keeps sitemap entries aligned with the routes supported by the exporter.
 */
final class SitemapIndexProcessor {
	/** Matches the URL or path of a post or page sitemap, the only child sitemaps with exported routes. */
	public const POST_SITEMAP_PATTERN = '#/wp-sitemap-posts-(?:post|page)-[0-9]+\.xml$#';

	/**
	 * Removes unsupported child sitemaps and returns supported sitemap URLs.
	 *
	 * @param string $xml WordPress-generated sitemap index.
	 * @return array{xml: string, urls: string[]} Filtered index and child sitemap URLs.
	 * @throws RenderException When the sitemap index cannot be parsed.
	 */
	public function process( string $xml ): array {
		$document = Markup::load_xml( $xml ) ?? throw new RenderException( 'invalid_xml', 'The sitemap index could not be parsed.' );

		$urls  = array();
		$xpath = new \DOMXPath( $document );
		// Match by local name so the filter works regardless of sitemap namespace prefixes.
		foreach ( $xpath->query( '//*[local-name()="sitemap"]' ) as $sitemap ) {
			$location = $xpath->query( './*[local-name()="loc"]', $sitemap )->item( 0 );
			if ( ! $location instanceof \DOMNode ) {
				continue;
			}
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native textContent property in camelCase.
			$url  = $location->textContent;
			$path = (string) UrlParser::parse( $url, PHP_URL_PATH );
			// Only page/post sitemaps have routes in this exporter; archive maps would point to missing output.
			if ( preg_match( self::POST_SITEMAP_PATTERN, $path ) ) {
				$urls[] = $url;
				continue;
			}
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native parentNode property in camelCase.
			$sitemap->parentNode->removeChild( $sitemap );
		}

		return array(
			'xml'  => (string) $document->saveXML(),
			'urls' => $urls,
		);
	}
}
