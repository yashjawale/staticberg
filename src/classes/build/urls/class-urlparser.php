<?php
/**
 * Parses URLs consistently in WordPress and standalone test contexts.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Uses WordPress URL normalization when available, with a native parser fallback.
 */
final class UrlParser {
	/**
	 * Parses a URL or extracts one of its components.
	 *
	 * @param string $url       URL to parse.
	 * @param int    $component Component constant, or -1 for all components.
	 * @return array<string, mixed>|string|int|null|false Parsed URL or component.
	 */
	public static function parse( string $url, int $component = -1 ): array|string|int|null|false {
		if ( function_exists( 'wp_parse_url' ) ) {
			return wp_parse_url( $url, $component );
		}

		// The fallback keeps pure URL-processing services testable without booting WordPress.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Use the native parser when WordPress is unavailable in standalone tests.
		return parse_url( $url, $component );
	}
}
