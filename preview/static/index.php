<?php
/**
 * Answers the requests to the static preview that no file answers.
 *
 * The preview blueprint writes this to the document root of a Playground that runs no WordPress. It is not part of
 * the plugin.
 *
 * @package Staticberg
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification -- There is no WordPress here, and only a path in this sandbox is read from the request.
// Playground asks for its landing page as "/?next=<path>".
if ( isset( $_GET['next'] ) ) {
	$staticberg_next = parse_url( (string) $_GET['next'] );
	$staticberg_path = '/' . ltrim( $staticberg_next['path'] ?? '', '/' );
	header( 'Location: ' . $staticberg_path . ( isset( $staticberg_next['query'] ) ? '?' . $staticberg_next['query'] : '' ) );
	exit;
}
// The request path still carries Playground's "/scope:<session>" prefix. The root itself is not part of the site.
$staticberg_request = preg_replace( '#^/scope:[^/]+#', '', (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) );
if ( in_array( $staticberg_request, array( '/', '/index.php' ), true ) ) {
	header( 'Location: /staticberg-preview/' );
	exit;
}

// Every other missing path gets the site's own "not found" page, as a static host would serve it.
http_response_code( 404 );
if ( is_file( '/wordpress/staticberg-preview/404.html' ) ) {
	readfile( '/wordpress/staticberg-preview/404.html' );
}
