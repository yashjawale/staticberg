<?php
/**
 * Renders one front-end request from the command line for the Playground loopback.
 *
 * Usage: php render.php <job file>. Writes `<job file>.status` and `<job file>.body`.
 *
 * @package Staticberg
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- Runs before WordPress loads, so its filesystem and URL helpers do not exist yet.
// Without a job file there is nothing to render, for example when requested from a browser.
if ( ! isset( $argv[1] ) ) {
	exit;
}

$staticberg_job  = $argv[1];
$staticberg_data = json_decode( (string) file_get_contents( $staticberg_job ), true );

$_SERVER['REQUEST_METHOD']  = 'GET';
$_SERVER['REQUEST_URI']     = $staticberg_data['uri'];
$_SERVER['HTTP_HOST']       = $staticberg_data['host'];
$_SERVER['SERVER_NAME']     = $staticberg_data['host'];
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['HTTPS']           = 'on';
$_SERVER['PHP_SELF']        = '/index.php';
parse_str( (string) parse_url( $staticberg_data['uri'], PHP_URL_QUERY ), $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Recreates the query of an anonymous front-end GET; nothing changes state.
// Without this cookie, Playground's automatic login answers with a redirect.
$_COOKIE['playground_auto_login_already_happened'] = '1';

ob_start();
// Registered before WordPress so the output is saved even when a redirect or feed ends the request early.
register_shutdown_function(
	static function () use ( $staticberg_job ): void {
		while ( ob_get_level() > 1 ) {
			ob_end_flush();
		}
		file_put_contents( $staticberg_job . '.body', (string) ob_get_clean() );
		file_put_contents( $staticberg_job . '.status', (string) ( http_response_code() ? http_response_code() : 200 ) );
	}
);

define( 'WP_USE_THEMES', true );
require $staticberg_data['root'] . 'wp-blog-header.php';
