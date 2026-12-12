<?php
/**
 * Development-only mu-plugin, mapped into the wp-env environment by `.wp-env.json`.
 *
 * Inside the wp-env containers `localhost:<published-port>` is not reachable, while the Docker service alias `wordpress`
 * reaches the web container. Pointing Staticberg's HTTP renderer at that alias lets builds run from WP-CLI and the admin.
 *
 * @package Staticberg
 */

add_filter(
	'staticberg_request_url',
	/**
	 * Replaces a localhost site URL with the wp-env service alias.
	 *
	 * @param string $site_url Configured public WordPress URL.
	 * @return string Reachable endpoint.
	 */
	static function ( string $site_url ): string {
		$parts = wp_parse_url( $site_url );
		if ( ! is_array( $parts ) || ! in_array( $parts['host'] ?? '', array( 'localhost', '127.0.0.1' ), true ) ) {
			return $site_url;
		}

		return 'http://wordpress' . ( $parts['path'] ?? '/' );
	}
);
