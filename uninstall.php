<?php
/**
 * Runs when Staticberg is deleted from WordPress.
 *
 * @package Staticberg
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Staticberg does not persist plugin-owned data yet, so there is nothing to remove.
