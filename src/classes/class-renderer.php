<?php
/**
 * Renders the homepage through WordPress's HTTP request lifecycle.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Traits\Singleton;

/**
 * Retrieves rendered homepage HTML from the current WordPress site.
 */
final class Renderer {
	use Singleton;

	/**
	 * Fetches the homepage over HTTP through WordPress's normal request lifecycle.
	 *
	 * @param string|null $request_url Optional internal URL for environments where the public site URL
	 *                                  is not reachable from the PHP process. The original site host is
	 *                                  retained in the HTTP Host header.
	 * @return string Rendered HTML.
	 * @throws RenderException When the request fails or does not return HTML.
	 */
	public function render_homepage( ?string $request_url = null ): string {
		$site_url   = home_url( '/' );
		$target_url = null === $request_url ? $site_url : $request_url;
		$site_host  = wp_parse_url( $site_url, PHP_URL_HOST );
		$site_port  = wp_parse_url( $site_url, PHP_URL_PORT );

		if ( ! is_string( $site_host ) || '' === $site_host ) {
			throw new RenderException( 'The WordPress homepage URL is invalid.', 5 );
		}

		$host_header = $site_host;
		if ( is_int( $site_port ) ) {
			$host_header .= ':' . $site_port;
		}

		$response = wp_remote_get(
			$target_url,
			array(
				'timeout'             => 30,
				'redirection'         => 0,
				'limit_response_size' => 10 * MB_IN_BYTES,
				'headers'             => array(
					'Accept' => 'text/html',
					'Host'   => $host_header,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			throw new RenderException( 'The homepage HTTP request failed.', 1 );
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status_code ) {
			throw new RenderException( 'The homepage returned an unsuccessful HTTP status.', 2 );
		}

		$content_type = (string) wp_remote_retrieve_header( $response, 'content-type' );
		if ( ! str_contains( strtolower( $content_type ), 'text/html' ) ) {
			throw new RenderException( 'The homepage response was not HTML.', 3 );
		}

		$html = (string) wp_remote_retrieve_body( $response );
		if ( '' === trim( $html ) ) {
			throw new RenderException( 'The homepage response was empty.', 4 );
		}

		return $html;
	}
}
