<?php
/**
 * Filters site feed entries to routes included in a Staticberg build.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Routing\RoutePlanner;

/**
 * Removes entries for private or otherwise unexported content.
 */
final class FeedDocumentProcessor {
	/**
	 * Keeps RSS/RDF items and Atom entries only when their linked route is exported.
	 *
	 * @param string   $xml         WordPress feed XML.
	 * @param string   $site_url    WordPress site URL.
	 * @param string[] $route_paths Planned output route paths.
	 * @return array{xml: string, removed: int} Filtered XML and the number of removed entries.
	 * @throws RenderException When the feed cannot be parsed.
	 */
	public function process( string $xml, string $site_url, array $route_paths ): array {
		$previous = libxml_use_internal_errors( true );
		$document = new \DOMDocument( '1.0', 'UTF-8' );
		$loaded   = $document->loadXML( $xml, LIBXML_NONET | LIBXML_NOBLANKS );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $loaded ) {
			throw new RenderException( 'A site feed could not be parsed.', 28 );
		}

		$routes  = array_fill_keys( $route_paths, true );
		$xpath   = new \DOMXPath( $document );
		$removed = 0;
		$entries = iterator_to_array( $xpath->query( '//*[local-name()="item" or local-name()="entry"]' ) );
		foreach ( $entries as $entry ) {
			$location = $xpath->query( './*[local-name()="link"]', $entry )->item( 0 );
			if ( $location instanceof \DOMElement && $location->hasAttribute( 'href' ) ) {
				$url = $location->getAttribute( 'href' );
			} elseif ( $location instanceof \DOMNode ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native camelCase textContent property.
				$url = $location->textContent;
			} else {
				$url = $entry instanceof \DOMElement
					? $entry->getAttributeNS( 'http://www.w3.org/1999/02/22-rdf-syntax-ns#', 'about' )
					: '';
			}

			try {
				$route = '' === trim( $url ) ? null : ( new RoutePlanner() )->plan( $site_url, array( trim( $url ) ) )[0] ?? null;
			} catch ( RenderException $exception ) {
				$route = null;
			}
			if ( null === $route || ! isset( $routes[ $route['path'] ] ) ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native camelCase parentNode property.
				$entry->parentNode?->removeChild( $entry );
				++$removed;
			}
		}
		// RDF feeds duplicate item URLs in rdf:Seq, so filter those references alongside item nodes.
		foreach ( iterator_to_array( $xpath->query( '//*[local-name()="li"]' ) ) as $reference ) {
			$url = $reference instanceof \DOMElement
				? $reference->getAttributeNS( 'http://www.w3.org/1999/02/22-rdf-syntax-ns#', 'resource' )
				: '';
			if ( '' === $url ) {
				continue;
			}
			try {
				$route = ( new RoutePlanner() )->plan( $site_url, array( $url ) )[0] ?? null;
			} catch ( RenderException $exception ) {
				$route = null;
			}
			if ( null === $route || ! isset( $routes[ $route['path'] ] ) ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native camelCase parentNode property.
				$reference->parentNode?->removeChild( $reference );
			}
		}

		return array(
			'xml'     => (string) $document->saveXML(),
			'removed' => $removed,
		);
	}
}
