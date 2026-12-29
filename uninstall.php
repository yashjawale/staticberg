<?php
/**
 * Runs when Staticberg is deleted from WordPress.
 *
 * @package Staticberg
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// How the last import from the admin screen went.
delete_option( 'staticberg_import_status' );
// The theme declaration remembered between source import and export.
delete_option( 'staticberg_themes' );
// Which GitHub themes were replaced, and the last check for a newer one.
delete_option( 'staticberg_replaced_themes' );
// Where installed plugins came from, and the last check for a newer one of each.
foreach ( array_keys( (array) get_option( 'staticberg_plugins', array() ) ) as $staticberg_slug ) {
	delete_transient( 'staticberg_plugin_update_' . $staticberg_slug );
}
delete_option( 'staticberg_plugins' );
delete_transient( 'staticberg_theme_update' );
// The Markdown documentation sections remembered the same way.
delete_option( 'staticberg_docs' );
delete_option( 'staticberg_search' );
// Build output, its records, and a lock or scheduled step left behind by a build.
require_once __DIR__ . '/vendor/autoload.php';
\Staticberg\Build\BuildStore::get_instance()->remove_all();
wp_unschedule_hook( \Staticberg\Build\BuildScheduler::HOOK );
delete_option( 'staticberg_build.lock' );
delete_option( 'staticberg_import.lock' );
