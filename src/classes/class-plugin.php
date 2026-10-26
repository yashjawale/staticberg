<?php
/**
 * Main plugin controller.
 *
 * @package Staticberg
 */

namespace Staticberg;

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
		Admin::get_instance()->init();
		CLI::get_instance()->init();
	}
}
