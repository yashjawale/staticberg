<?php
/**
 * Parses and assembles URLs consistently in WordPress and standalone test contexts.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Uses WordPress URL normalization when available, with a native parser fallback, and holds the small URL
 * operations the build pipeline repeats: assembling parsed parts, comparing sites, and removing install prefixes.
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

	/**
	 * Tells whether a string can be a site's public URL.
	 *
	 * @param string $url URL to check.
	 * @return bool True for an absolute http or https URL without credentials, query, or fragment.
	 */
	public static function is_destination( string $url ): bool {
		// The parser is lenient about spaces and quotes, which no usable address contains.
		if ( preg_match( '/[\s"\'<>\\\\]/', $url ) ) {
			return false;
		}
		$parts = self::parse( $url );

		return is_array( $parts ) && in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true ) && ! empty( $parts['host'] )
			&& ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) && ! isset( $parts['query'] ) && ! isset( $parts['fragment'] );
	}

	/**
	 * Formats the host and optional port of parsed URL parts, as used in a Host header.
	 *
	 * @param array<string, mixed> $parts Parsed URL with a host.
	 * @return string `host` or `host:port`.
	 */
	public static function authority( array $parts ): string {
		return $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
	}

	/**
	 * Formats the origin of parsed URL parts.
	 *
	 * @param array<string, mixed> $parts          Parsed URL with a host.
	 * @param string               $default_scheme Scheme to use when the parts have none.
	 * @return string `scheme://host[:port]` without a trailing slash.
	 */
	public static function origin( array $parts, string $default_scheme = 'https' ): string {
		return ( $parts['scheme'] ?? $default_scheme ) . '://' . self::authority( $parts );
	}

	/**
	 * Formats the path and query of parsed URL parts; the fragment is left out.
	 *
	 * @param array<string, mixed> $parts Parsed URL.
	 * @return string Path, `/` when empty, followed by `?query` when present.
	 */
	public static function path_and_query( array $parts ): string {
		return ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
	}

	/**
	 * Tells whether a path names a file WordPress serves from disk, such as an uploaded PDF or a stylesheet.
	 *
	 * Pages are exported as routes, so only addresses under `wp-content` or `wp-includes` that name a file count.
	 * PHP files are left out: fetching one would run it rather than copy it.
	 *
	 * @param string $path URL path.
	 * @return bool Whether it is copied like any other asset.
	 */
	public static function is_file_path( string $path ): bool {
		return 1 === preg_match( '#(?:^|/)wp-(?:content|includes)/(?:[^/]*/)*[^/]*\.(?!(?:php\d?|phtml|phar)$)[a-z0-9]+$#i', $path );
	}

	/**
	 * Removes a WordPress subdirectory install's path prefix, since routes and assets are rooted at the site.
	 *
	 * @param string $path      URL path.
	 * @param string $base_path Site path, such as `/blog` or `/blog/`; empty for a root install.
	 * @return string The path below the site, or the unchanged path when it is outside it. Empty when the path is the site root without a slash.
	 */
	public static function strip_base_path( string $path, string $base_path ): string {
		$base_path = rtrim( $base_path, '/' );
		if ( '' !== $base_path && ( $path === $base_path || str_starts_with( $path, $base_path . '/' ) ) ) {
			return substr( $path, strlen( $base_path ) );
		}

		return $path;
	}

	/**
	 * Checks whether a parsed URL targets the same host and port as the site; a relative URL always does.
	 *
	 * @param array<string, mixed> $url  Parsed URL to check.
	 * @param array<string, mixed> $site Parsed WordPress site URL.
	 * @return bool Whether the URL is local to the site.
	 */
	public static function is_same_site( array $url, array $site ): bool {
		if ( ! isset( $url['host'] ) ) {
			return true;
		}
		if ( strtolower( $url['host'] ) !== strtolower( $site['host'] ) ) {
			return false;
		}

		// Scheme differences alone do not make a same-host resource external; explicit port differences still do.
		if ( isset( $url['port'], $site['port'] ) ) {
			return (int) $url['port'] === (int) $site['port'];
		}

		return ! isset( $url['port'] ) && ! isset( $site['port'] );
	}

	/**
	 * Resolves a reference path against a base path the way a browser does.
	 *
	 * Dot segments are removed (percent-encoded dots included), a `..` above the root stays at the root, and a trailing
	 * slash is kept. The caller adds the origin, query, and fragment, because each caller treats those differently.
	 *
	 * @param string $reference_path Path of the reference, relative or root-relative.
	 * @param string $base_path      Path of the page or stylesheet that holds the reference.
	 * @return string Absolute path beginning with `/`.
	 */
	public static function resolve_path( string $reference_path, string $base_path ): string {
		$segments = array();
		if ( ! str_starts_with( $reference_path, '/' ) ) {
			// A relative reference starts from the base's directory, not the base file.
			$directory = str_ends_with( $base_path, '/' ) ? $base_path : dirname( $base_path ) . '/';
			$segments  = array_values( array_filter( explode( '/', trim( $directory, '/' ) ), 'strlen' ) );
		}

		foreach ( explode( '/', $reference_path ) as $segment ) {
			// Compare decoded so `%2e%2e` cannot slip past as an ordinary name; the emitted segment stays as written.
			$decoded = rawurldecode( $segment );
			if ( '' === $decoded || '.' === $decoded ) {
				continue;
			}
			if ( '..' === $decoded ) {
				array_pop( $segments );
				continue;
			}
			$segments[] = $segment;
		}

		$resolved = '/' . implode( '/', $segments );
		if ( str_ends_with( $reference_path, '/' ) && ! str_ends_with( $resolved, '/' ) ) {
			$resolved .= '/';
		}

		return $resolved;
	}
}
