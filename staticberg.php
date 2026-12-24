<?php
/**
 * Plugin Name: Staticberg
 * Description: Build static sites from WordPress.
 * Version: 0.1.0
 * Requires at least: 7.1
 * Requires PHP: 8.4
 * Text Domain: staticberg
 * License: GPL-2.0-or-later
 *
 * @package Staticberg
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/vendor/autoload.php';

\Staticberg\Plugin::get_instance()->init();

// A deactivated plugin cannot run its scheduled build steps.
register_deactivation_hook( __FILE__, array( \Staticberg\Build\BuildScheduler::get_instance(), 'unschedule' ) );
