<?php
/**
 * Provides a capability-protected admin page for homepage ZIP downloads.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Build\BuildService;
use Staticberg\Build\ExportLock;
use Staticberg\Build\OutputPackager;
use Staticberg\Build\RenderException;
use Staticberg\Source\SourceException;
use Staticberg\Source\SourceFilesystem;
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
		add_action( 'admin_post_staticberg_export', array( $this, 'download_export' ) );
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
		wp_add_inline_script(
			'staticberg-admin',
			'window.staticbergAdmin = ' . wp_json_encode(
				array(
					'actionUrl' => admin_url( 'admin-post.php' ),
					'nonce'     => wp_create_nonce( 'staticberg_export' ),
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
	public function download_export(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to export this site.', 'staticberg' ) ), 403 );
		}
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'staticberg_export' ) ) {
			wp_send_json_error( array( 'message' => __( 'Your security token has expired. Refresh the page and try again.', 'staticberg' ) ), 403 );
		}

		$destination_url = isset( $_POST['destination_url'] ) ? esc_url_raw( wp_unslash( $_POST['destination_url'] ) ) : '';
		$destination     = wp_parse_url( $destination_url );
		if ( ! is_array( $destination ) || ! in_array( $destination['scheme'] ?? '', array( 'http', 'https' ), true ) || empty( $destination['host'] ) || isset( $destination['user'] ) || isset( $destination['pass'] ) ) {
			$this->send_export_error( 'invalid_url' );
		}

		$lock = ExportLock::get_instance();
		if ( ! $lock->acquire() ) {
			$this->send_export_error( 'export_running' );
		}
		// A fatal error or PHP's time limit skips the release below, and must not block exports until the lock expires.
		$is_locked = true;
		register_shutdown_function(
			static function () use ( $lock, &$is_locked ): void {
				if ( $is_locked ) {
					$lock->release();
				}
			}
		);

		$temp_file = wp_tempnam( 'staticberg-export' );
		if ( false === $temp_file ) {
			$lock->release();
			$is_locked = false;
			$this->send_export_error( 'temporary_directory' );
		}
		wp_delete_file( $temp_file );
		$output_dir   = $temp_file . '-site';
		$archive      = $temp_file . '.zip';
		$error_code   = '';
		$failed_route = null;

		try {
			BuildService::get_instance()->build( $destination_url, $output_dir );
			OutputPackager::get_instance()->create_zip( $output_dir, $archive );
		} catch ( \Throwable $exception ) {
			$error_code   = $this->get_actionable_export_error_code( $exception );
			$failed_route = $exception instanceof RenderException ? $exception->get_failed_route() : null;
		}
		try {
			SourceFilesystem::remove_tree( $output_dir );
		} catch ( SourceException $exception ) {
			// The build's own failure, if any, is the more useful diagnostic; otherwise do not hide a failed cleanup.
			$error_code = '' === $error_code ? 'build_failed' : $error_code;
		}
		// The build is over; sending the archive does not need to block the next one.
		$lock->release();
		$is_locked = false;

		if ( '' !== $error_code ) {
			if ( file_exists( $archive ) ) {
				wp_delete_file( $archive );
			}
			$this->send_export_error( $error_code, $failed_route );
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
	 * Ends the request with a safe, non-sensitive error for the admin UI.
	 *
	 * @param string                                 $error_code   Allowlisted error code.
	 * @param array{route: string, status: int}|null $failed_route Page that failed to render, when one did.
	 */
	private function send_export_error( string $error_code, ?array $failed_route = null ): void {
		$statuses = array(
			'invalid_url'    => 400,
			'export_running' => 409,
		);
		wp_send_json_error(
			array( 'message' => trim( $this->get_export_error_message( $error_code ) . ' ' . $this->describe_failed_route( $failed_route ) ) ),
			$statuses[ $error_code ] ?? 500
		);
	}

	/**
	 * Names the page that failed to render, so the message points at something to open.
	 *
	 * @param array{route: string, status: int}|null $failed_route Page that failed to render.
	 * @return string Translated sentence, or an empty string without a page.
	 */
	private function describe_failed_route( ?array $failed_route ): string {
		if ( null === $failed_route ) {
			return '';
		}
		if ( 0 === $failed_route['status'] ) {
			/* translators: %s: address of the page, without the host. */
			return sprintf( __( 'No response for %s.', 'staticberg' ), $failed_route['route'] );
		}

		/* translators: 1: address of the page, without the host, 2: HTTP status code. */
		return sprintf( __( '%1$s returned HTTP status %2$d.', 'staticberg' ), $failed_route['route'], $failed_route['status'] );
	}

	/**
	 * Gets the translated message for an export error code.
	 *
	 * @param string $error_code Error code to convert to a translated message.
	 * @return string Error message, or an empty string for an unknown code.
	 */
	private function get_export_error_message( string $error_code ): string {
		$messages = array(
			'invalid_url'         => __( 'Enter a valid HTTP or HTTPS destination URL.', 'staticberg' ),
			'export_running'      => __( 'An export is already running. Wait for it to finish, then try again.', 'staticberg' ),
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
		return match ( $exception->get_error_code() ) {
			'render_request_failed', 'unexpected_status' => 'render_failed',
			'invalid_site_url' => 'invalid_url',
			'unsupported_content_type', 'empty_response', 'invalid_html', 'invalid_xml' => 'unsupported_content',
			'asset_request_failed' => 'missing_asset',
			'unsafe_asset_path' => 'unsafe_asset',
			'response_too_large', 'asset_too_large' => 'response_too_large',
			default => 'build_failed',
		};
	}
}
