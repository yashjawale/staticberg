<?php
/**
 * Provides a capability-protected admin page for homepage ZIP downloads.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Traits\Singleton;

/**
 * Adapts the shared build and packaging services to WordPress administration.
 */
final class Admin {
	use Singleton;

	/**
	 * Registers admin routes once.
	 */
	public function init(): void {
		add_action( 'admin_menu', array( $this, 'register_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'admin_post_staticberg_export_homepage', array( $this, 'download_homepage' ) );
	}

	/**
	 * Adds the Staticberg tool page.
	 */
	public function register_page(): void {
		add_menu_page(
			esc_html__( 'Staticberg Export', 'staticberg' ),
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

		$plugin_file = dirname( __DIR__, 2 ) . '/staticberg.php';
		$asset_dir   = dirname( __DIR__, 2 ) . '/assets/admin';
		$asset_url   = 'assets/admin';
		if ( ! file_exists( $asset_dir . '/index.asset.php' ) ) {
			$asset_dir = dirname( __DIR__, 2 ) . '/build/admin';
			$asset_url = 'build/admin';
		}
		$asset_file = $asset_dir . '/index.asset.php';
		$asset      = file_exists( $asset_file ) ? require $asset_file : array(
			'dependencies' => array( 'wp-element', 'wp-components' ),
			'version'      => '0.1.0',
		);
		wp_enqueue_script(
			'staticberg-admin',
			plugins_url( $asset_url . '/index.js', $plugin_file ),
			$asset['dependencies'],
			$asset['version'],
			true
		);
		wp_enqueue_style( 'wp-components' );
		$admin_css = $asset_dir . '/style-index.css';
		if ( file_exists( $admin_css ) ) {
			wp_enqueue_style(
				'staticberg-admin',
				plugins_url( $asset_url . '/style-index.css', $plugin_file ),
				array( 'wp-components' ),
				$asset['version']
			);
		}
		wp_add_inline_script(
			'staticberg-admin',
			'window.staticbergAdmin = ' . wp_json_encode(
				array(
					'actionUrl' => admin_url( 'admin-post.php' ),
					'nonce'     => wp_create_nonce( 'staticberg_export_homepage' ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Renders the minimal destination URL form.
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to export this site.', 'staticberg' ) );
		}
		?>
		<div class="wrap"><div id="staticberg-admin"></div></div>
		<?php
	}

	/**
	 * Builds and streams the static site ZIP after checking authorization and input.
	 */
	public function download_homepage(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to export this site.', 'staticberg' ), 403 );
		}
		check_admin_referer( 'staticberg_export_homepage' );

		$destination_url = isset( $_POST['destination_url'] ) ? esc_url_raw( wp_unslash( $_POST['destination_url'] ) ) : '';
		$destination     = wp_parse_url( $destination_url );
		if ( ! is_array( $destination ) || ! in_array( $destination['scheme'] ?? '', array( 'http', 'https' ), true ) || empty( $destination['host'] ) || isset( $destination['user'] ) || isset( $destination['pass'] ) ) {
			wp_die( esc_html__( 'Enter a valid HTTP or HTTPS destination URL.', 'staticberg' ), 400 );
		}

		$temp_file = wp_tempnam( 'staticberg-export' );
		if ( false === $temp_file ) {
			wp_die( esc_html__( 'A temporary build location could not be created.', 'staticberg' ), 500 );
		}
		wp_delete_file( $temp_file );
		$output_dir    = $temp_file . '-site';
		$archive       = $temp_file . '.zip';
		$error_message = '';

		try {
			BuildService::get_instance()->build( $destination_url, $output_dir );
			OutputPackager::get_instance()->create_zip( $output_dir, $archive );
		} catch ( RenderException $exception ) {
			$error_message = $exception->getMessage();
		} finally {
			$this->remove_tree( $output_dir );
		}

		if ( '' !== $error_message ) {
			if ( file_exists( $archive ) ) {
				wp_delete_file( $archive );
			}
			wp_die( esc_html( $error_message ), 500 );
		}

		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="staticberg-export.zip"' );
		header( 'Content-Length: ' . (string) filesize( $archive ) );
		try {
			// Stream the completed archive directly to the authorized download response.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
			readfile( $archive );
		} finally {
			wp_delete_file( $archive );
		}

		exit;
	}

	/**
	 * Removes a temporary export tree, including nested directories.
	 *
	 * @param string $path Temporary root path.
	 */
	private function remove_tree( string $path ): void {
		if ( ! is_dir( $path ) ) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $entry ) {
			if ( $entry->isDir() && ! $entry->isLink() ) {
				// This tree was created under this request's unique temporary path.
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				rmdir( $entry->getPathname() );
			} else {
				wp_delete_file( $entry->getPathname() );
			}
		}
		// This tree was created under this request's unique temporary path.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		rmdir( $path );
	}
}
