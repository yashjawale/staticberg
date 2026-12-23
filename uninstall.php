<?php
/**
 * Runs when Staticberg is deleted from WordPress.
 *
 * @package Staticberg
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// The theme declaration remembered between source import and export.
delete_option( 'staticberg_themes' );
// The Markdown documentation sections remembered the same way.
delete_option( 'staticberg_docs' );
// A lock left behind by an export that was killed.
delete_option( 'staticberg_export.lock' );
