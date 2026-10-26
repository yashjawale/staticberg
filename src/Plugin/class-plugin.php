<?php
/**
 * Main plugin controller.
 *
 * @package Staticberg
 */

namespace Staticberg\Plugin;

use Staticberg\Admin\Admin;
use Staticberg\Cli\CLI;

use Staticberg\PortableSource\PortableIdMapper;

use Staticberg\Traits\Singleton;

/**
 * Coordinates plugin startup.
 */
final class Plugin {
	use Singleton;

	/**
	 * Registers plugin integrations.
	 */
	public function init(): void {
		add_action( 'transition_post_status', array( new PortableIdMapper(), 'assign_newly_published' ), 10, 3 );
		Admin::get_instance()->init();
		CLI::get_instance()->init();
	}
}
