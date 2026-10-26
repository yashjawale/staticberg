<?php
/**
 * Provides a capability-protected admin page for homepage ZIP downloads.
 *
 * @package Staticberg
 */

namespace Staticberg\Admin;

use Staticberg\Build\BuildService;
use Staticberg\Build\OutputPackager;
use Staticberg\Build\RenderException;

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

		$plugin_dir  = dirname( __DIR__, 2 );
		$plugin_file = $plugin_dir . '/staticberg.php';
		$asset_dir   = $plugin_dir . '/assets/admin';
		$asset_url   = 'assets/admin';
		if ( ! file_exists( $asset_dir . '/index.asset.php' ) ) {
			$asset_dir = $plugin_dir . '/build/admin';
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
		wp_set_script_translations( 'staticberg-admin', 'staticberg', dirname( $plugin_file ) . '/languages' );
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
					'error'     => $this->get_export_error_message(),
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
			wp_die( esc_html__( 'You are not allowed to export this site.', 'staticberg' ), '', array( 'response' => 403 ) );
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
			$message = __( 'You are not allowed to export this site.', 'staticberg' );
			if ( wp_is_json_request() ) {
				wp_send_json_error( array( 'message' => $message ), 403 );
			}
			wp_die( esc_html( $message ), 403 );
		}
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'staticberg_export_homepage' ) ) {
			$message = __( 'Your security token has expired. Refresh the page and try again.', 'staticberg' );
			if ( wp_is_json_request() ) {
				wp_send_json_error( array( 'message' => $message ), 403 );
			}
			wp_die( esc_html( $message ), 403 );
		}

		$destination_url = isset( $_POST['destination_url'] ) ? esc_url_raw( wp_unslash( $_POST['destination_url'] ) ) : '';
		$destination     = wp_parse_url( $destination_url );
		if ( ! is_array( $destination ) || ! in_array( $destination['scheme'] ?? '', array( 'http', 'https' ), true ) || empty( $destination['host'] ) || isset( $destination['user'] ) || isset( $destination['pass'] ) ) {
			$this->redirect_with_export_error( 'invalid_url' );
		}

		$temp_file = wp_tempnam( 'staticberg-export' );
		if ( false === $temp_file ) {
			$this->redirect_with_export_error( 'temporary_directory' );
		}
		wp_delete_file( $temp_file );
		$output_dir = $temp_file . '-site';
		$archive    = $temp_file . '.zip';
		$error_code = '';

		try {
			BuildService::get_instance()->build( $destination_url, $output_dir );
			OutputPackager::get_instance()->create_zip( $output_dir, $archive );
		} catch ( \Throwable $exception ) {
			$error_code = $this->get_actionable_export_error_code( $exception );
		} finally {
			$this->remove_tree( $output_dir );
		}

		if ( '' !== $error_code ) {
			if ( file_exists( $archive ) ) {
				wp_delete_file( $archive );
			}
			$this->redirect_with_export_error( $error_code );
		}

		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="staticberg-export.zip"' );
		header( 'Content-Length: ' . (string) filesize( $archive ) );
		try {
			// Stream the completed archive directly to the authorized download response.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Stream the generated archive bytes directly to the authorized download response.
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
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove a directory created inside this request's private temporary build tree.
				rmdir( $entry->getPathname() );
			} else {
				wp_delete_file( $entry->getPathname() );
			}
		}
		// This tree was created under this request's unique temporary path.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the private temporary build root created for this request.
		rmdir( $path );
	}

	/**
	 * Redirects to the admin page with a safe, non-sensitive error code.
	 *
	 * @param string $error_code Allowlisted error code displayed by the admin UI.
	 */
	private function redirect_with_export_error( string $error_code ): void {
		if ( wp_is_json_request() ) {
			$status = 'invalid_url' === $error_code ? 400 : 500;
			wp_send_json_error(
				array( 'message' => $this->get_export_error_message( $error_code ) ),
				$status
			);
		}

		$url = add_query_arg(
			array(
				'page'                    => 'staticberg-export',
				'staticberg_export_error' => $error_code,
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Gets a translated message for a recognized export error query parameter.
	 *
	 * @param string $error_code Error code to convert to a translated message.
	 * @return string Error message, or an empty string when no known error is present.
	 */
	private function get_export_error_message( string $error_code = '' ): string {
		if ( '' === $error_code ) {
			// This only reads a display code from the GET query; it does not perform an action.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This only reads an allowlisted display code from GET and performs no state change.
			$error_code = isset( $_GET['staticberg_export_error'] ) ? sanitize_key( wp_unslash( $_GET['staticberg_export_error'] ) ) : '';
		}
		$messages = array(
			'invalid_url'         => __( 'Enter a valid HTTP or HTTPS destination URL.', 'staticberg' ),
			'temporary_directory' => __( 'A temporary build location could not be created. Please try again.', 'staticberg' ),
			'build_failed'        => __( 'The static export could not be built. Check that the homepage can be rendered, then try again.', 'staticberg' ),
			'render_failed'       => __( 'A published route could not be rendered. Check that its URL loads successfully without authentication or redirects.', 'staticberg' ),
			'unsupported_content' => __( 'A published route returned an unsupported or empty response. Ensure routes return HTML, XML, or plain text.', 'staticberg' ),
			'missing_asset'       => __( 'A referenced local asset could not be downloaded. Check that the file exists and is publicly accessible.', 'staticberg' ),
			'unsafe_asset'        => __( 'A local asset uses an unsafe path and was not exported. Correct the referenced URL before exporting again.', 'staticberg' ),
			'response_too_large'  => __( 'A rendered page or required asset exceeded the 10 MB page or 100 MB asset limit. Reduce its size and export again.', 'staticberg' ),
		);

		return $messages[ $error_code ] ?? '';
	}

	/**
	 * Maps internal failures to safe, actionable export diagnostics.
	 *
	 * @param \Throwable $exception Build or archive failure.
	 * @return string Allowlisted error code for the admin interface.
	 */
	private function get_actionable_export_error_code( \Throwable $exception ): string {
		if ( ! $exception instanceof RenderException ) {
			return 'build_failed';
		}

		// Convert stable internal codes to safe presentation categories; do not expose exception text in admin responses.
		if ( in_array( $exception->get_error_code(), array( '1', '2' ), true ) ) {
			return 'render_failed';
		}
		if ( '5' === $exception->get_error_code() ) {
			return 'invalid_url';
		}
		if ( in_array( $exception->get_error_code(), array( '3', '4', '9', '28', '29', '32', '33' ), true ) ) {
			return 'unsupported_content';
		}
		if ( '10' === $exception->get_error_code() ) {
			return 'missing_asset';
		}
		if ( '13' === $exception->get_error_code() ) {
			return 'unsafe_asset';
		}
		if ( in_array( $exception->get_error_code(), array( '36', '37' ), true ) ) {
			return 'response_too_large';
		}

		return 'build_failed';
	}
}
