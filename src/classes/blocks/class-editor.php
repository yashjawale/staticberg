<?php
/**
 * Loads the plugin's additions to the block editor.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Traits\Singleton;

/**
 * Adds the alert variations of the group block, the kind choice of an alert and the language choice of the code block.
 */
final class Editor {
	use Singleton;

	/**
	 * Registers the hook.
	 */
	public function init(): void {
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue' ) );
	}

	/**
	 * Enqueues the editor script.
	 */
	public function enqueue(): void {
		$plugin_dir  = dirname( __DIR__, 3 );
		$plugin_file = $plugin_dir . '/staticberg.php';
		$asset_url   = 'assets/editor';
		if ( ! file_exists( $plugin_dir . '/' . $asset_url . '/index.asset.php' ) ) {
			$asset_url = 'build/editor';
		}
		// A source checkout has nothing to load until `npm run build:editor` has run.
		if ( ! file_exists( $plugin_dir . '/' . $asset_url . '/index.asset.php' ) ) {
			return;
		}
		$asset = require $plugin_dir . '/' . $asset_url . '/index.asset.php';
		wp_enqueue_script(
			'staticberg-editor',
			plugins_url( $asset_url . '/index.js', $plugin_file ),
			$asset['dependencies'],
			$asset['version'],
			true
		);
		wp_set_script_translations( 'staticberg-editor', 'staticberg', $plugin_dir . '/languages' );
	}
}
