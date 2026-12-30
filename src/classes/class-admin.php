<?php
/**
 * Provides the capability-protected Staticberg admin screen.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Traits\Singleton;

/**
 * Adds the admin screen, whose app talks to {@see BuildRestApi}.
 */
final class Admin {
	use Singleton;

	/**
	 * Registers admin routes once.
	 */
	public function init(): void {
		add_action( 'admin_menu', array( $this, 'register_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
	}

	/**
	 * Adds the Staticberg tool page.
	 */
	public function register_page(): void {
		add_menu_page(
			esc_html__( 'Staticberg', 'staticberg' ),
			esc_html__( 'Staticberg', 'staticberg' ),
			'manage_options',
			'staticberg-export',
			array( $this, 'render_page' ),
			'dashicons-download'
		);
	}

	/**
	 * Loads WordPress component-based UI assets only on the Staticberg page.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 */
	public function enqueue_admin_assets( string $hook_suffix ): void {
		if ( 'toplevel_page_staticberg-export' !== $hook_suffix ) {
			return;
		}

		$plugin_dir  = dirname( __DIR__, 2 );
		$plugin_file = $plugin_dir . '/staticberg.php';
		$asset_dir   = $plugin_dir . '/assets/admin';
		$asset_url   = 'assets/admin';
		if ( ! file_exists( $asset_dir . '/index.asset.php' ) ) {
			$asset_dir = $plugin_dir . '/build/admin';
			$asset_url = 'build/admin';
		}
		// A source checkout has nothing to load until `npm run build:admin` has run.
		if ( ! file_exists( $asset_dir . '/index.asset.php' ) ) {
			return;
		}
		$asset = require $asset_dir . '/index.asset.php';
		wp_enqueue_script(
			'staticberg-admin',
			plugins_url( $asset_url . '/index.js', $plugin_file ),
			$asset['dependencies'],
			$asset['version'],
			true
		);
		wp_set_script_translations( 'staticberg-admin', 'staticberg', dirname( $plugin_file ) . '/languages' );
		wp_enqueue_style( 'wp-components' );
		wp_enqueue_style(
			'staticberg-admin',
			plugins_url( $asset_url . '/style-index.css', $plugin_file ),
			array( 'wp-components' ),
			$asset['version']
		);
	}

	/**
	 * Renders the element the admin app mounts in.
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to export this site.', 'staticberg' ), '', array( 'response' => 403 ) );
		}
		?>
		<div class="wrap"><div id="staticberg-admin"></div></div>
		<?php
	}
}
