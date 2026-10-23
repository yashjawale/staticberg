<?php
/**
 * Renders site routes through WordPress's HTTP request lifecycle.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Traits\Singleton;

/**
 * Retrieves rendered documents from the current WordPress site.
 */
final class Renderer {
	use Singleton;

	/** Maximum response body size accepted for one rendered route. */
	private const MAX_RESPONSE_BYTES = 10 * 1024 * 1024;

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
		return $this->render_url( home_url( '/' ), $request_url );
	}

	/**
	 * Fetches a published route through WordPress's normal HTTP request lifecycle.
	 *
	 * @param string      $url         Public URL of the route to render.
	 * @param string|null $request_url Optional reachable homepage endpoint.
	 * @return string Rendered HTML.
	 * @throws RenderException When the request fails or does not return HTML.
	 */
	public function render_url( string $url, ?string $request_url = null ): string {
		$document = $this->render_document( $url, $request_url );
		if ( ! str_contains( strtolower( $document['content_type'] ), 'text/html' ) ) {
			throw new RenderException( 'The rendered route response was not HTML.', 3 );
		}

		return $document['body'];
	}

	/**
	 * Fetches a route and returns its body and response media type.
	 *
	 * @param string      $url         Public URL of the route to render.
	 * @param string|null $request_url Optional reachable homepage endpoint.
	 * @return array{body: string, content_type: string} Rendered document and media type.
	 * @throws RenderException When the request fails, is unsupported, or is empty.
	 */
	public function render_document( string $url, ?string $request_url = null ): array {
		// Use the reachable endpoint's authority with the public route path; the Host header below selects the WordPress site.
		$site_url   = home_url( '/' );
		$endpoint   = $this->get_request_url( $request_url, $site_url );
		$route      = wp_parse_url( $url );
		$endpoint   = wp_parse_url( $endpoint );
		$target_url = is_array( $route ) && is_array( $endpoint )
			? ( $endpoint['scheme'] ?? 'http' ) . '://' . $endpoint['host'] . ( isset( $endpoint['port'] ) ? ':' . $endpoint['port'] : '' ) . ( $route['path'] ?? '/' ) . ( isset( $route['query'] ) ? '?' . $route['query'] : '' )
			: '';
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
				'limit_response_size' => self::MAX_RESPONSE_BYTES,
				'headers'             => array(
					'Accept' => 'text/html, application/xml, text/xml, application/rss+xml, application/atom+xml, application/rdf+xml',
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

		$content_type  = (string) wp_remote_retrieve_header( $response, 'content-type' );
		$allowed_types = array( 'text/html', 'text/plain', 'application/xml', 'text/xml', 'application/rss+xml', 'application/atom+xml', 'application/rdf+xml' );
		$media_type    = strtolower( trim( explode( ';', $content_type )[0] ) );
		if ( ! in_array( $media_type, $allowed_types, true ) ) {
			throw new RenderException( 'The rendered route response has an unsupported content type.', 3 );
		}

		$html            = (string) wp_remote_retrieve_body( $response );
		$content_length  = wp_remote_retrieve_header( $response, 'content-length' );
		$reported_length = is_numeric( $content_length ) ? (int) $content_length : null;
		// WordPress may silently cap the body; Content-Length detects truncation when the returned body is exactly at that cap.
		if ( strlen( $html ) > self::MAX_RESPONSE_BYTES || ( null !== $reported_length && $reported_length > self::MAX_RESPONSE_BYTES ) || ( strlen( $html ) === self::MAX_RESPONSE_BYTES && null === $reported_length ) ) {
			throw new RenderException( 'The rendered route response exceeded the maximum supported size.', 36 );
		}
		if ( '' === trim( $html ) ) {
			throw new RenderException( 'The homepage response was empty.', 4 );
		}

		return array(
			'body'         => $html,
			'content_type' => $media_type,
		);
	}

	/**
	 * Resolves the HTTP endpoint used to render the WordPress homepage.
	 *
	 * In wp-env, the CLI and web containers share a Docker network; the `wordpress` service alias
	 * reaches the web container while `localhost:<published-port>` does not.
	 *
	 * @param string|null $request_url Explicit reachable endpoint, when supplied.
	 * @param string|null $site_url    Configured public WordPress URL; defaults to home_url().
	 * @return string HTTP endpoint.
	 */
	public function get_request_url( ?string $request_url = null, ?string $site_url = null ): string {
		if ( null !== $request_url ) {
			return $request_url;
		}

		$site_url = null === $site_url ? home_url( '/' ) : $site_url;
		$host     = wp_parse_url( $site_url, PHP_URL_HOST );
		if ( 'local' === wp_get_environment_type() && in_array( $host, array( 'localhost', '127.0.0.1' ), true ) ) {
			$path = wp_parse_url( $site_url, PHP_URL_PATH );
			return 'http://wordpress' . ( is_string( $path ) ? $path : '/' );
		}

		return $site_url;
	}
}
