<?php
/**
 * Router for PHP's built-in web server, giving WordPress pretty permalinks.
 *
 * Files that exist (assets, wp-login.php, wp-admin) are served as they are; every other path is handled by index.php.
 *
 * @package Staticberg
 */

$staticberg_path = (string) parse_url( $_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH );
$staticberg_file = $_SERVER['DOCUMENT_ROOT'] . $staticberg_path;

if ( '/' !== $staticberg_path && is_file( $staticberg_file ) ) {
	return false;
}

$_SERVER['SCRIPT_NAME']     = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $_SERVER['DOCUMENT_ROOT'] . '/index.php';
require $_SERVER['DOCUMENT_ROOT'] . '/index.php';
