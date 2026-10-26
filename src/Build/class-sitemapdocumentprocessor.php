<?php
/**
 * Filters sitemap URL sets to routes included in a Staticberg build.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Routing\RoutePlanner;

/**
 * Removes unsupported, private, and otherwise unexported sitemap locations.
 */
final class SitemapDocumentProcessor {
	/**
	 * Keeps only locations whose routes are present in the build's route plan.
	 *
	 * @param string   $xml         WordPress child sitemap XML.
	 * @param string   $site_url    WordPress site URL.
	 * @param string[] $route_paths Planned output route paths.
	 * @return array{xml: string, removed: int} Filtered XML and the number of removed locations.
	 * @throws RenderException When the child sitemap cannot be parsed.
	 */
	public function process( string $xml, string $site_url, array $route_paths ): array {
		$previous = libxml_use_internal_errors( true );
		$document = new \DOMDocument( '1.0', 'UTF-8' );
		$loaded   = $document->loadXML( $xml, LIBXML_NONET | LIBXML_NOBLANKS );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $loaded ) {
			throw new RenderException( 'A sitemap child could not be parsed.', 29 );
		}

		$routes  = array_fill_keys( $route_paths, true );
		$xpath   = new \DOMXPath( $document );
		$removed = 0;
		foreach ( iterator_to_array( $xpath->query( '//*[local-name()="url"]' ) ) as $entry ) {
			$location = $xpath->query( './*[local-name()="loc"]', $entry )->item( 0 );
			if ( ! $location instanceof \DOMNode ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native camelCase parentNode property.
				$entry->parentNode?->removeChild( $entry );
				++$removed;
				continue;
			}

			try {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native camelCase textContent property.
				$route = ( new RoutePlanner() )->plan( $site_url, array( trim( $location->textContent ) ) )[0] ?? null;
			} catch ( RenderException $exception ) {
				$route = null;
			}
			if ( null === $route || ! isset( $routes[ $route['path'] ] ) ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native camelCase parentNode property.
				$entry->parentNode?->removeChild( $entry );
				++$removed;
			}
		}

		return array(
			'xml'     => (string) $document->saveXML(),
			'removed' => $removed,
		);
	}
}
