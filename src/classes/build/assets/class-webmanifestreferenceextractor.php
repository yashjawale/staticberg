<?php
/**
 * Extracts image references from a web app manifest.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Reads the icon, screenshot, and shortcut image URLs a web manifest names, exactly as written.
 */
final class WebManifestReferenceExtractor {
	/**
	 * Finds icon and screenshot URLs referenced by a web manifest.
	 *
	 * References are returned unresolved; the caller resolves them against the manifest's own URL, as it does for stylesheets.
	 *
	 * @param string $json Manifest JSON data.
	 * @return string[] Referenced image URLs as written in the manifest.
	 */
	public function extract( string $json ): array {
		$manifest = json_decode( $json, true );
		if ( ! is_array( $manifest ) ) {
			return array();
		}

		$references = array();
		$icons      = is_array( $manifest['icons'] ?? null ) ? $manifest['icons'] : array();
		if ( is_array( $manifest['screenshots'] ?? null ) ) {
			$icons = array_merge( $icons, $manifest['screenshots'] );
		}
		if ( is_array( $manifest['shortcuts'] ?? null ) ) {
			foreach ( $manifest['shortcuts'] as $shortcut ) {
				if ( is_array( $shortcut ) && is_array( $shortcut['icons'] ?? null ) ) {
					$icons = array_merge( $icons, $shortcut['icons'] );
				}
			}
		}

		foreach ( $icons as $icon ) {
			if ( ! is_array( $icon ) || ! is_string( $icon['src'] ?? null ) || '' === $icon['src'] ) {
				continue;
			}
			$references[] = $icon['src'];
		}

		return array_values( array_unique( $references ) );
	}
}
