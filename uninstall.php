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
// Where installed themes and plugins came from, and the last check for a newer release of each.
foreach ( array( 'theme', 'plugin' ) as $staticberg_type ) {
	foreach ( array_keys( (array) get_option( "staticberg_{$staticberg_type}s", array() ) ) as $staticberg_slug ) {
		delete_transient( "staticberg_{$staticberg_type}_update_{$staticberg_slug}" );
	}
	delete_option( "staticberg_{$staticberg_type}s" );
}
// The Markdown documentation sections remembered the same way.
delete_option( 'staticberg_docs' );
delete_option( 'staticberg_search' );
// Build output, its records, and a lock or scheduled step left behind by a build.
require_once __DIR__ . '/vendor/autoload.php';
\Staticberg\Build\BuildStore::get_instance()->remove_all();
wp_unschedule_hook( \Staticberg\Build\BuildScheduler::HOOK );
delete_option( 'staticberg_build.lock' );
delete_option( 'staticberg_import.lock' );
