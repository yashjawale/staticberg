<?php
/**
 * Filters WordPress feeds and sitemaps to the routes included in a Staticberg build.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Removes feed entries and sitemap locations that point at private, unsupported, or otherwise unexported content.
 */
final class XmlRouteFilter {
	/** Matches the URL or path of a post type's or taxonomy's sitemap, capturing which of the two and its name. */
	public const CHILD_SITEMAP_PATTERN = '#/wp-sitemap-(posts|taxonomies)-([a-z0-9_-]+)-[0-9]+\.xml$#';

	/** Namespace of RDF attributes such as `rdf:about` and `rdf:resource`. */
	private const RDF_NAMESPACE = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#';

	/**
	 * Keeps RSS/RDF items and Atom entries only when their linked route is exported.
	 *
	 * @param string   $xml         WordPress feed XML.
	 * @param string   $site_url    WordPress site URL.
	 * @param string[] $route_paths Planned output route paths.
	 * @return array{xml: string, removed: int} Filtered XML and the number of removed entries.
	 * @throws RenderException When the feed cannot be parsed.
	 */
	public function filter_feed( string $xml, string $site_url, array $route_paths ): array {
		$document = Markup::load_xml( $xml ) ?? throw new RenderException( 'invalid_xml', 'A site feed could not be parsed.' );

		$routes  = array_fill_keys( $route_paths, true );
		$xpath   = new \DOMXPath( $document );
		$removed = 0;
		foreach ( iterator_to_array( $xpath->query( '//*[local-name()="item" or local-name()="entry"]' ) ) as $entry ) {
			$location = $xpath->query( './*[local-name()="link"]', $entry )->item( 0 );
			if ( $location instanceof \DOMElement && $location->hasAttribute( 'href' ) ) {
				$url = $location->getAttribute( 'href' );
			} elseif ( $location instanceof \DOMNode ) {
				$url = $location->textContent; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native camelCase textContent property.
			} else {
				$url = $entry instanceof \DOMElement ? $entry->getAttributeNS( self::RDF_NAMESPACE, 'about' ) : '';
			}

			if ( ! $this->is_exported( $site_url, $routes, $url ) ) {
				$this->remove( $entry );
				++$removed;
			}
		}

		// RDF feeds duplicate item URLs in rdf:Seq, so filter those references alongside item nodes; they are not counted as removed entries.
		foreach ( iterator_to_array( $xpath->query( '//*[local-name()="li"]' ) ) as $reference ) {
			$url = $reference instanceof \DOMElement ? $reference->getAttributeNS( self::RDF_NAMESPACE, 'resource' ) : '';
			if ( '' !== $url && ! $this->is_exported( $site_url, $routes, $url ) ) {
				$this->remove( $reference );
			}
		}

		return array(
			'xml'     => (string) $document->saveXML(),
			'removed' => $removed,
		);
	}

	/**
	 * Keeps sitemap `<url>` entries only when their location is an exported route.
	 *
	 * @param string   $xml         Child sitemap XML.
	 * @param string   $site_url    WordPress site URL.
	 * @param string[] $route_paths Planned output route paths.
	 * @return array{xml: string, removed: int} Filtered XML and the number of removed locations.
	 * @throws RenderException When the sitemap cannot be parsed.
	 */
	public function filter_sitemap( string $xml, string $site_url, array $route_paths ): array {
		$document = Markup::load_xml( $xml ) ?? throw new RenderException( 'invalid_xml', 'A sitemap child could not be parsed.' );

		$routes  = array_fill_keys( $route_paths, true );
		$xpath   = new \DOMXPath( $document );
		$removed = 0;
		foreach ( iterator_to_array( $xpath->query( '//*[local-name()="url"]' ) ) as $entry ) {
			$location = $xpath->query( './*[local-name()="loc"]', $entry )->item( 0 );
			if ( ! $location instanceof \DOMNode || ! $this->is_exported( $site_url, $routes, $location->textContent ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native camelCase textContent property.
				$this->remove( $entry );
				++$removed;
			}
		}

		return array(
			'xml'     => (string) $document->saveXML(),
			'removed' => $removed,
		);
	}

	/**
	 * Removes unsupported child sitemaps from a sitemap index and returns the supported ones.
	 *
	 * @param string   $xml        WordPress-generated sitemap index.
	 * @param string[] $taxonomies Taxonomies whose term pages are exported.
	 * @return array{xml: string, urls: string[]} Filtered index and child sitemap URLs.
	 * @throws RenderException When the sitemap index cannot be parsed.
	 */
	public function filter_sitemap_index( string $xml, array $taxonomies ): array {
		$document = Markup::load_xml( $xml ) ?? throw new RenderException( 'invalid_xml', 'The sitemap index could not be parsed.' );

		$urls  = array();
		$xpath = new \DOMXPath( $document );
		// Match by local name so the filter works regardless of sitemap namespace prefixes.
		foreach ( $xpath->query( '//*[local-name()="sitemap"]' ) as $sitemap ) {
			$location = $xpath->query( './*[local-name()="loc"]', $sitemap )->item( 0 );
			if ( ! $location instanceof \DOMNode ) {
				continue;
			}
			$url  = $location->textContent; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native camelCase textContent property.
			$path = (string) UrlParser::parse( $url, PHP_URL_PATH );
			// Author maps, and maps of taxonomies without pages such as post formats, would list pages that are not exported.
			if ( preg_match( self::CHILD_SITEMAP_PATTERN, $path, $matches ) && ( 'posts' === $matches[1] || in_array( $matches[2], $taxonomies, true ) ) ) {
				$urls[] = $url;
				continue;
			}
			$this->remove( $sitemap );
		}

		return array(
			'xml'  => (string) $document->saveXML(),
			'urls' => $urls,
		);
	}

	/**
	 * Tells whether a URL maps to a route that is part of the build.
	 *
	 * @param string              $site_url WordPress site URL.
	 * @param array<string, true> $routes   Planned output paths, as keys.
	 * @param string              $url      Entry URL from the document.
	 * @return bool True when the URL is a same-site route with planned output.
	 */
	private function is_exported( string $site_url, array $routes, string $url ): bool {
		$route = ( new RoutePlanner() )->plan_one( $site_url, $url );

		return null !== $route && isset( $routes[ $route['path'] ] );
	}

	/**
	 * Detaches a node from its document.
	 *
	 * @param \DOMNode $node Node to remove.
	 */
	private function remove( \DOMNode $node ): void {
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native camelCase parentNode property.
		$node->parentNode?->removeChild( $node );
	}
}
