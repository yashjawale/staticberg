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
		add_action( 'admin_post_staticberg_export_homepage', array( $this, 'download_homepage' ) );
	}

	/**
	 * Adds the Staticberg tool page.
	 */
	public function register_page(): void {
		add_management_page(
			esc_html__( 'Staticberg Export', 'staticberg' ),
			esc_html__( 'Staticberg Export', 'staticberg' ),
			'manage_options',
			'staticberg-export',
			array( $this, 'render_page' )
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
		<div class="wrap">
			<h1><?php echo esc_html__( 'Staticberg Export', 'staticberg' ); ?></h1>
			<p><?php echo esc_html__( 'Build a static copy of the homepage and download it as a ZIP file.', 'staticberg' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="staticberg_export_homepage" />
				<?php wp_nonce_field( 'staticberg_export_homepage' ); ?>
				<p>
					<label for="staticberg-destination-url"><?php echo esc_html__( 'Published destination URL', 'staticberg' ); ?></label><br />
					<input id="staticberg-destination-url" name="destination_url" type="url" class="regular-text" required placeholder="https://example.com/my-project/" />
				</p>
				<?php submit_button( __( 'Build and download ZIP', 'staticberg' ) ); ?>
			</form>
		</div>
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
