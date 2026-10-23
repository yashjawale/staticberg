<?php
/**
 * Maps discovered WordPress routes to safe static output paths.
 *
 * @package Staticberg
 */

namespace Staticberg;

/**
 * Plans deterministic output paths for a finite set of published routes.
 */
final class RoutePlanner {
	/**
	 * Maps same-site route URLs to directory-index output paths.
	 *
	 * @param string   $site_url WordPress homepage URL.
	 * @param string[] $urls Discovered public route URLs.
	 * @return list<array{url: string, path: string}> Planned route records.
	 * @throws RenderException When URLs are invalid, unsafe, external, or collide.
	 */
	public function plan( string $site_url, array $urls ): array {
		$site = $this->parse_url( $site_url );
		if ( ! is_array( $site ) || empty( $site['host'] ) ) {
			throw new RenderException( 'The WordPress homepage URL is invalid.', 24 );
		}

		$routes = array();
		foreach ( array_unique( $urls ) as $url ) {
			$parts = $this->parse_url( $url );
			if ( ! is_array( $parts ) || strtolower( $parts['host'] ?? '' ) !== strtolower( $site['host'] ) ) {
				throw new RenderException( 'A published route could not be mapped to the WordPress site.', 24 );
			}

			// WordPress subdirectory prefixes belong to the authoring install, not the published route tree.
			$base_path = rtrim( $site['path'] ?? '', '/' );
			$path      = $parts['path'] ?? '/';
			if ( '' !== $base_path && ( $path === $base_path || str_starts_with( $path, $base_path . '/' ) ) ) {
				$path = substr( $path, strlen( $base_path ) );
			}

			$relative = trim( rawurldecode( $path ), '/' );
			$segments = '' === $relative ? array() : explode( '/', $relative );
			if ( str_contains( $relative, '\\' ) || str_contains( $relative, "\0" ) || in_array( '.', $segments, true ) || in_array( '..', $segments, true ) ) {
				throw new RenderException( 'A published route contains an unsafe output path.', 25 );
			}

			// Keep machine-readable endpoints as files; serve page routes through directory indexes.
			$basename    = basename( $relative );
			$output_path = preg_match( '/\.(?:xml|txt)$/i', $basename )
				? $relative
				: ( '' === $relative ? '' : $relative . '/' ) . 'index.html';
			if ( isset( $routes[ $output_path ] ) ) {
				throw new RenderException( 'Two published routes map to the same static output path.', 26 );
			}

			$routes[ $output_path ] = array(
				'url'  => $url,
				'path' => $output_path,
			);
		}

		return array_values( $routes );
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

		// The native parser keeps this route-mapping service unit-testable without WordPress.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The native parser supports standalone tests without loading WordPress.
		return parse_url( $url );
	}
}
