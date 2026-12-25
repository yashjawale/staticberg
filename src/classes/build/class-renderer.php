<?php
/**
 * Renders site routes through WordPress's HTTP request lifecycle.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Traits\Singleton;

/**
 * Retrieves rendered documents from the current WordPress site.
 */
final class Renderer {
	use Singleton;

	/** Maximum response body size accepted for one rendered route. */
	private const MAX_RESPONSE_BYTES = 10 * 1024 * 1024;

	/**
	 * Fetches a route and returns its body and response media type.
	 *
	 * @param string      $url         Public URL of the route to render.
	 * @param string|null $request_url Optional reachable homepage endpoint.
	 * @param bool        $allow_not_found Accept a 404 response for the generated error page only.
	 * @return array{body: string, content_type: string} Rendered document and media type.
	 * @throws RenderException When the request fails, is unsupported, or is empty.
	 */
	public function render_document( string $url, ?string $request_url = null, bool $allow_not_found = false ): array {
		// Use the reachable endpoint's authority with the public route path; the Host header below selects the WordPress site.
		$site_url   = home_url( '/' );
		$endpoint   = $this->get_request_url( $request_url, $site_url );
		$route      = UrlParser::parse( $url );
		$endpoint   = UrlParser::parse( $endpoint );
		$target_url = is_array( $route ) && is_array( $endpoint ) && ! empty( $endpoint['host'] )
			? UrlParser::origin( $endpoint, 'http' ) . UrlParser::path_and_query( $route )
			: '';
		$site       = UrlParser::parse( $site_url );
		if ( ! is_array( $site ) || empty( $site['host'] ) ) {
			throw new RenderException( 'invalid_site_url', 'The WordPress site URL is invalid.' );
		}

		$response = wp_remote_get(
			$target_url,
			array(
				'timeout'             => 30,
				'redirection'         => 0,
				'limit_response_size' => self::MAX_RESPONSE_BYTES,
				'headers'             => array(
					'Accept'              => 'text/html, application/xml, text/xml, application/rss+xml, application/atom+xml, application/rdf+xml',
					'Host'                => UrlParser::authority( $site ),
					// Tells the plugin on the answering side to leave out what the static site must not show.
					RenderRequest::HEADER => '1',
				),
			)
		);

		$path = is_array( $route ) ? UrlParser::path_and_query( $route ) : $url;
		if ( is_wp_error( $response ) ) {
			$failed_route = array(
				'route'  => $path,
				'status' => 0,
			);
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text CLI diagnostic; the admin escapes the structured route when it renders it.
			throw new RenderException( 'render_request_failed', sprintf( 'The HTTP request for %1$s failed: %2$s', $path, $response->get_error_message() ), null, $failed_route );
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		if ( $allow_not_found ? 404 !== $status_code : 200 !== $status_code ) {
			$failed_route = array(
				'route'  => $path,
				'status' => $status_code,
			);
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text CLI diagnostic; the admin escapes the structured route when it renders it.
			throw new RenderException( 'unexpected_status', sprintf( '%1$s returned HTTP status %2$d.', $path, $status_code ), null, $failed_route );
		}

		$content_type  = (string) wp_remote_retrieve_header( $response, 'content-type' );
		$allowed_types = array( 'text/html', 'text/plain', 'application/xml', 'text/xml', 'application/rss+xml', 'application/atom+xml', 'application/rdf+xml' );
		$media_type    = strtolower( trim( explode( ';', $content_type )[0] ) );
		if ( ! in_array( $media_type, $allowed_types, true ) ) {
			throw new RenderException( 'unsupported_content_type', 'The rendered route response has an unsupported content type.' );
		}

		$html = (string) wp_remote_retrieve_body( $response );
		if ( self::exceeds_size_limit( $response, self::MAX_RESPONSE_BYTES ) ) {
			throw new RenderException( 'response_too_large', 'The rendered route response exceeded the maximum supported size.' );
		}
		if ( '' === trim( $html ) ) {
			throw new RenderException( 'empty_response', 'A route returned an empty response.' );
		}

		return array(
			'body'         => $html,
			'content_type' => $media_type,
		);
	}

	/**
	 * Checks whether a response was larger than a size limit passed as `limit_response_size`.
	 *
	 * WordPress silently truncates the body at that limit, so a body exactly at the limit is only trusted when
	 * Content-Length proves it is complete.
	 *
	 * @param array<string, mixed> $response Successful `wp_remote_get()` response.
	 * @param int                  $limit    Maximum accepted body size in bytes.
	 * @return bool Whether the body is, or may have been truncated from, a larger response.
	 */
	public static function exceeds_size_limit( array $response, int $limit ): bool {
		$length          = strlen( (string) wp_remote_retrieve_body( $response ) );
		$content_length  = wp_remote_retrieve_header( $response, 'content-length' );
		$reported_length = is_numeric( $content_length ) ? (int) $content_length : null;

		return $length > $limit || ( null !== $reported_length && $reported_length > $limit ) || ( $length === $limit && null === $reported_length );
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
		$host     = UrlParser::parse( $site_url, PHP_URL_HOST );
		if ( 'local' === wp_get_environment_type() && in_array( $host, array( 'localhost', '127.0.0.1' ), true ) ) {
			$path = UrlParser::parse( $site_url, PHP_URL_PATH );
			return 'http://wordpress' . ( is_string( $path ) ? $path : '/' );
		}

		return $site_url;
	}
}
