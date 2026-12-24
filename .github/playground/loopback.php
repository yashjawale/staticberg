<?php
/**
 * Plugin Name: Staticberg Playground loopback
 * Description: Answers the site's requests to itself, which WordPress Playground cannot serve over HTTP.
 *
 * Installed as a must-use plugin by the preview blueprint only. It is not part of the released plugin.
 *
 * @package Staticberg
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter( 'pre_http_request', 'staticberg_playground_loopback', 10, 3 );

// Each page is rendered in its own PHP subprocess, and Playground sometimes stalls while running one. With the default
// 8-second build steps the preview rarely finished; 1-second steps make its default site build reliably. A larger site
// can still stall, which this helper cannot recover from.
add_filter( 'staticberg/step_seconds', static fn(): float => 1.0 );

add_action( 'admin_notices', 'staticberg_playground_notice' );

// Playground cannot send itself the request that starts WP-Cron, so background builds move through the screen's
// progress requests here, and the screen says to keep the page open. The admin's update checks call other hosts
// through PHP and can hold up a request past Playground's 25-second limit, so this disposable preview skips them.
if ( ! defined( 'DISABLE_WP_CRON' ) ) {
	define( 'DISABLE_WP_CRON', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core's own constant, set for the preview site.
}
add_action(
	'admin_init',
	static function (): void {
		remove_action( 'admin_init', '_maybe_update_core' );
		remove_action( 'admin_init', '_maybe_update_plugins' );
		remove_action( 'admin_init', '_maybe_update_themes' );
	},
	0
);

/**
 * Explains on the Staticberg screen why a very early build can fail.
 *
 * Playground boots without most static files and adds them a few seconds later. PHP cannot wait for
 * them inside a request, so the visitor retries instead.
 */
function staticberg_playground_notice(): void {
	if ( 'toplevel_page_staticberg-export' !== get_current_screen()?->id ) {
		return;
	}
	wp_admin_notice(
		esc_html__( 'This is a Playground preview. Playground is still downloading some files just after it starts: if a build reports a missing file, wait a few seconds and build again.', 'staticberg' ),
		array( 'type' => 'info' )
	);
}

/**
 * Serves a GET request for this site from disk or from a separate PHP process.
 *
 * @param false|array<string, mixed>|WP_Error $response Response from an earlier filter, or false.
 * @param array<string, mixed>                $args     Request arguments.
 * @param string                              $url      Requested URL.
 * @return false|array<string, mixed>|WP_Error The local response, or the given value for other requests.
 */
function staticberg_playground_loopback( $response, array $args, string $url ) {
	$home      = wp_parse_url( home_url( '/' ) );
	$request   = wp_parse_url( $url );
	$home_path = $home['path'] ?? '/';
	$path      = $request['path'] ?? '/';

	// Other hosts and other methods, such as the WP-Cron POST, keep their normal behavior.
	if ( false !== $response || 'GET' !== ( $args['method'] ?? 'GET' ) || ( $request['host'] ?? '' ) !== $home['host'] || ! str_starts_with( $path, $home_path ) ) {
		return $response;
	}

	$root = (string) realpath( ABSPATH );
	$file = realpath( ABSPATH . rawurldecode( substr( $path, strlen( $home_path ) ) ) );
	// realpath() resolves `..` and symlinks, so this keeps the read inside WordPress.
	if ( false !== $file && is_file( $file ) && str_starts_with( $file, $root . '/' ) && ! str_ends_with( $file, '.php' ) ) {
		$types = array(
			'css' => 'text/css',
			'js'  => 'application/javascript',
		);
		$type  = $types[ pathinfo( $file, PATHINFO_EXTENSION ) ] ?? ( wp_check_filetype( $file )['type'] ? wp_check_filetype( $file )['type'] : 'application/octet-stream' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a local file, not a URL.
		return staticberg_playground_response( 200, $type, (string) file_get_contents( $file ), $args );
	}

	return staticberg_playground_render( $path . ( isset( $request['query'] ) ? '?' . $request['query'] : '' ), $args );
}

/**
 * Renders a WordPress route in a new PHP process, so it gets fresh query and template state.
 *
 * @param string               $uri  Request path and query string.
 * @param array<string, mixed> $args Request arguments.
 * @return array<string, mixed>|WP_Error The rendered response, or an error when rendering did not finish.
 */
function staticberg_playground_render( string $uri, array $args ) {
	// Builds run in REST requests, which do not load the file that declares wp_tempnam().
	require_once ABSPATH . 'wp-admin/includes/file.php';
	$job = wp_tempnam( 'staticberg-render' );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Private temporary file in a disposable sandbox.
	file_put_contents(
		$job,
		wp_json_encode(
			array(
				'uri'  => $uri,
				'host' => wp_parse_url( home_url(), PHP_URL_HOST ),
				'root' => ABSPATH,
			)
		)
	);

	try {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Playground runs PHP subprocesses; arguments are fixed paths, not request data.
		$process = proc_open( array( 'php', __DIR__ . '/staticberg-playground/render.php', $job ), array(), $pipes );
		if ( is_resource( $process ) ) {
			proc_close( $process );
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local temporary files written by the render process.
		$status = is_file( $job . '.status' ) ? (int) file_get_contents( $job . '.status' ) : 0;
		if ( 0 === $status ) {
			return new WP_Error( 'staticberg_playground_render', __( 'The page could not be rendered in Playground.', 'staticberg' ) );
		}
		$body = (string) file_get_contents( $job . '.body' );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		// The subprocess does not report response headers, so the media type comes from the route and body.
		if ( str_ends_with( $uri, 'robots.txt' ) ) {
			$type = 'text/plain';
		} else {
			$type = str_starts_with( ltrim( $body ), '<?xml' ) ? 'application/xml' : 'text/html';
		}

		return staticberg_playground_response( $status, $type, $body, $args );
	} finally {
		foreach ( array( $job, $job . '.status', $job . '.body' ) as $temporary ) {
			if ( is_file( $temporary ) ) {
				wp_delete_file( $temporary );
			}
		}
	}
}

/**
 * Builds a response in the shape returned by the WordPress HTTP API.
 *
 * @param int                  $status HTTP status code.
 * @param string               $type   Media type.
 * @param string               $body   Response body.
 * @param array<string, mixed> $args   Request arguments.
 * @return array<string, mixed> HTTP API response.
 */
function staticberg_playground_response( int $status, string $type, string $body, array $args ): array {
	$length = strlen( $body );
	// Truncate as a real request would, so callers still detect oversized responses.
	if ( ! empty( $args['limit_response_size'] ) ) {
		$body = substr( $body, 0, (int) $args['limit_response_size'] );
	}

	return array(
		'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary(
			array(
				'content-type'   => $type,
				'content-length' => (string) $length,
			)
		),
		'body'     => $body,
		'response' => array(
			'code'    => $status,
			'message' => get_status_header_desc( $status ),
		),
		'cookies'  => array(),
		'filename' => null,
	);
}
