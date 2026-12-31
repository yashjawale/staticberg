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
	 * Registers the hooks.
	 */
	public function init(): void {
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue' ) );
		add_action( 'enqueue_block_assets', array( $this, 'enqueue_canvas_styles' ) );
	}

	/**
	 * Enqueues the editor script.
	 */
	public function enqueue(): void {
		$asset_url = self::asset_url();
		if ( null === $asset_url ) {
			return;
		}
		$plugin_dir = dirname( __DIR__, 3 );
		$asset      = require $plugin_dir . '/' . $asset_url . '/index.asset.php';
		wp_enqueue_script(
			'staticberg-editor',
			plugins_url( $asset_url . '/index.js', $plugin_dir . '/staticberg.php' ),
			$asset['dependencies'],
			$asset['version'],
			true
		);
		wp_set_script_translations( 'staticberg-editor', 'staticberg', $plugin_dir . '/languages' );
	}

	/**
	 * Gives the editor's canvas the styles of what the script marks in it, which the canvas does not get from
	 * the script's own hook.
	 */
	public function enqueue_canvas_styles(): void {
		$asset_url = self::asset_url();
		// The hook also runs on the public site.
		if ( ! is_admin() || null === $asset_url ) {
			return;
		}
		$plugin_dir = dirname( __DIR__, 3 );
		wp_enqueue_style(
			'staticberg-editor',
			plugins_url( $asset_url . '/style-index.css', $plugin_dir . '/staticberg.php' ),
			array(),
			(string) hash_file( 'crc32b', $plugin_dir . '/' . $asset_url . '/style-index.css' )
		);
	}

	/**
	 * Finds the compiled editor script and styles: in a release, or where a source checkout builds them.
	 *
	 * @return string|null Path within the plugin, or null in a checkout where `npm run build:editor` has not run.
	 */
	private static function asset_url(): ?string {
		foreach ( array( 'assets/editor', 'build/editor' ) as $asset_url ) {
			if ( file_exists( dirname( __DIR__, 3 ) . '/' . $asset_url . '/index.asset.php' ) ) {
				return $asset_url;
			}
		}

		return null;
	}
}
