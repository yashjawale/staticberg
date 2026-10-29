<?php
/**
 * Removes WordPress authoring hosts from portable content URLs.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

/**
 * Rewrites links to this workspace's home/site URLs as portable relative URLs.
 */
final class PortableSiteUrlReferences {
	/**
	 * Rewrites only URLs whose origin and home path belong to this WordPress installation.
	 *
	 * @param string $content Gutenberg content or serialized block attributes.
	 * @return string Content without this workspace's authoring host.
	 */
	public function to_portable( string $content ): string {
		$origins = array_unique( array_filter( array( home_url( '/' ), site_url( '/' ) ) ) );
		// Match URL-shaped values in markup, including protocol-relative links, before origin normalization.
		return (string) preg_replace_callback(
			'~(?:(?:https?:)?//)[^\s"\'<>]+~i',
			static function ( array $matched ) use ( $origins ): string {
				$url = $matched[0];
				foreach ( $origins as $origin ) {
					$portable = self::relative_to_origin( $url, $origin );
					if ( null !== $portable ) {
						return $portable;
					}
				}
				return $url;
			},
			$content
		);
	}

	/**
	 * Converts an absolute URL to a relative URL when it belongs to one WordPress origin.
	 *
	 * @param string $url Candidate absolute URL.
	 * @param string $origin WordPress root URL.
	 * @return string|null Relative URL, or null if the origin does not match.
	 */
	private static function relative_to_origin( string $url, string $origin ): ?string {
		$target = wp_parse_url( $url );
		$root   = wp_parse_url( $origin );
		if ( ! is_array( $target ) || ! is_array( $root ) || ! self::hosts_match( (string) ( $target['host'] ?? '' ), (string) ( $root['host'] ?? '' ) ) || (int) ( $target['port'] ?? 0 ) !== (int) ( $root['port'] ?? 0 ) ) {
			return null;
		}
		$root_path = rtrim( (string) ( $root['path'] ?? '' ), '/' );
		$path      = (string) ( $target['path'] ?? '/' );
		if ( '' !== $root_path && $path !== $root_path && ! str_starts_with( $path, $root_path . '/' ) ) {
			return null;
		}
		$path = '' === $root_path ? $path : substr( $path, strlen( $root_path ) );
		if ( '' === $path ) {
			$path = '/';
		}
		return $path . ( isset( $target['query'] ) ? '?' . $target['query'] : '' ) . ( isset( $target['fragment'] ) ? '#' . $target['fragment'] : '' );
	}

	/**
	 * Accepts exact hosts and their www/non-www aliases without matching suffix lookalikes.
	 *
	 * @param string $target_host Candidate URL host.
	 * @param string $root_host WordPress home/site host.
	 * @return bool Whether these represent the same host.
	 */
	private static function hosts_match( string $target_host, string $root_host ): bool {
		$target_host = strtolower( $target_host );
		$root_host   = strtolower( $root_host );
		$target_base = str_starts_with( $target_host, 'www.' ) ? substr( $target_host, 4 ) : $target_host;
		$root_base   = str_starts_with( $root_host, 'www.' ) ? substr( $root_host, 4 ) : $root_host;
		return '' !== $target_base && $target_base === $root_base;
	}
}
