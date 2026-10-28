<?php
/**
 * Restores WordPress options and removes the temporary admin HTTP test plugin.
 *
 * @package Staticberg\Tests
 */

$fixture_directory = __DIR__ . '/.admin-source-http';
$backup_path       = $fixture_directory . '/backup.json';
$backup            = is_file( $backup_path ) ? json_decode( (string) file_get_contents( $backup_path ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read this test's own backup file.
if ( ! is_array( $backup ) ) {
	return;
}
foreach ( $backup['options'] as $name => $option ) {
	if ( $option['exists'] ) {
		update_option( $name, $option['value'], false );
	} else {
		delete_option( $name );
	}
}
if ( is_file( $backup['mu_plugin'] ) ) {
	wp_delete_file( $backup['mu_plugin'] );
}
