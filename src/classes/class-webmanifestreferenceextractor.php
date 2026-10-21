<?php
/**
 * Extracts local icon references from a web app manifest.
 *
 * @package Staticberg
 */

namespace Staticberg;

/**
 * Resolves web manifest icon URLs relative to the manifest location.
 */
final class WebManifestReferenceExtractor {
	/**
	 * Finds icon and screenshot URLs referenced by a web manifest.
	 *
	 * @param string $json         Manifest JSON data.
	 * @param string $manifest_url Public URL of the manifest.
	 * @return string[] Referenced image URLs.
	 */
	public function extract( string $json, string $manifest_url ): array {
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
			$reference = $this->resolve_url( $icon['src'], $manifest_url );
			if ( null !== $reference ) {
				$references[] = $reference;
			}
		}

		return array_values( array_unique( $references ) );
	}

	/**
	 * Resolves an icon URL relative to the manifest while preserving external URLs.
	 *
	 * @param string $url         Icon URL.
	 * @param string $manifest_url Manifest URL.
	 * @return string|null Absolute URL, or null for non-fetchable schemes.
	 */
	private function resolve_url( string $url, string $manifest_url ): ?string {
		if ( str_starts_with( $url, 'data:' ) || str_starts_with( $url, 'blob:' ) ) {
			return null;
		}
		if ( preg_match( '#^https?://#i', $url ) ) {
			return $url;
		}

		$manifest = $this->parse_url( $manifest_url );
		if ( false === $manifest || empty( $manifest['host'] ) || empty( $manifest['scheme'] ) ) {
			return null;
		}
		$origin = $manifest['scheme'] . '://' . $manifest['host'] . ( isset( $manifest['port'] ) ? ':' . $manifest['port'] : '' );
		if ( str_starts_with( $url, '//' ) ) {
			return $manifest['scheme'] . ':' . $url;
		}
		$reference = $this->parse_url( $url );
		if ( false === $reference || isset( $reference['host'] ) ) {
			return null;
		}
		$directory = trim( dirname( $manifest['path'] ?? '/' ), '/' );
		$segments  = str_starts_with( $url, '/' ) || '' === $directory ? array() : explode( '/', $directory );
		foreach ( explode( '/', $reference['path'] ?? '' ) as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			}
			if ( '..' === $segment ) {
				if ( empty( $segments ) ) {
					return null;
				}
				array_pop( $segments );
				continue;
			}
			$segments[] = $segment;
		}

		$resolved = $origin . '/' . implode( '/', $segments );
		if ( isset( $reference['query'] ) ) {
			$resolved .= '?' . $reference['query'];
		}
		if ( isset( $reference['fragment'] ) ) {
			$resolved .= '#' . $reference['fragment'];
		}

		return $resolved;
	}

	/**
	 * Parses URLs in WordPress or standalone unit-test contexts.
	 *
	 * @param string $url URL to parse.
	 * @return array<string, mixed>|false Parsed URL components.
	 */
	private function parse_url( string $url ): array|false {
		if ( function_exists( 'wp_parse_url' ) ) {
			return wp_parse_url( $url );
		}

		// The native parser keeps this extractor unit-testable without WordPress.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The native parser supports standalone unit tests.
		return parse_url( $url );
	}
}
