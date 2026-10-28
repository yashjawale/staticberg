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
use Staticberg\PortableSource\PortableSourceArchive;
use Staticberg\PortableSource\PortableSourceExporter;
use Staticberg\PortableSource\PortableSourceImporter;
use Staticberg\PortableSource\PortableSourceReader;
use Staticberg\PortableSource\PortableSourceWriter;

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
		add_action( 'admin_post_staticberg_export_source', array( $this, 'download_source' ) );
		add_action( 'admin_post_staticberg_import_source', array( $this, 'import_source' ) );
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
					'actionUrl'    => admin_url( 'admin-post.php' ),
					'nonce'        => wp_create_nonce( 'staticberg_export_homepage' ),
					'error'        => $this->get_export_error_message(),
					'sourceNonce'  => wp_create_nonce( 'staticberg_source_action' ),
					'sourceError'  => $this->get_source_error_message(),
					'sourceNotice' => $this->get_source_notice(),
					'hasSource'    => is_string( get_option( 'staticberg_source_identity', '' ) ) && wp_is_uuid( get_option( 'staticberg_source_identity', '' ), 4 ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Imports a source ZIP and retains its validated snapshot privately for subsequent exports.
	 *
	 * @throws \RuntimeException When extraction, import, or snapshot publication fails.
	 */
	public function import_source(): void {
		$this->authorize_source_action();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The upload is processed only after authorize_source_action verifies capability and nonce; PHP upload metadata is validated below.
		if ( ! isset( $_FILES['source_zip'] ) || ! is_array( $_FILES['source_zip'] ) || UPLOAD_ERR_OK !== (int) ( $_FILES['source_zip']['error'] ?? UPLOAD_ERR_NO_FILE ) ) {
			$this->source_action_error( 'upload' );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Capability and nonce were verified; archive path/type are validated before extraction.
		$file = $_FILES['source_zip'];
		if ( ! is_string( $file['tmp_name'] ?? null ) || ! is_uploaded_file( $file['tmp_name'] ) || 'zip' !== strtolower( pathinfo( sanitize_file_name( (string) ( $file['name'] ?? '' ) ), PATHINFO_EXTENSION ) ) ) {
			$this->source_action_error( 'invalid_archive' );
		}
		$root = $this->private_source_root();
		$temp = $root . DIRECTORY_SEPARATOR . 'incoming-' . wp_generate_uuid4();
		try {
			if ( ! wp_mkdir_p( $temp ) ) {
				throw new \RuntimeException( 'Private source staging could not be created.' );
			}
			$extracted = $temp . DIRECTORY_SEPARATOR . 'source';
			( new PortableSourceArchive() )->extract( $file['tmp_name'], $extracted );
			$source = ( new PortableSourceReader() )->read( $extracted );
			( new PortableSourceImporter() )->import( $source, $extracted );
			$active = $root . DIRECTORY_SEPARATOR . 'active';
			$next   = $root . DIRECTORY_SEPARATOR . 'snapshot-' . wp_generate_uuid4();
			if ( ! rename( $extracted, $next ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomically promote this request's already-validated private snapshot.
				throw new \RuntimeException( 'The imported source snapshot could not be retained.' );
			}
			$previous = $root . DIRECTORY_SEPARATOR . 'previous-' . wp_generate_uuid4();
			if ( is_dir( $active ) && ! rename( $active, $previous ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Rotate the retained snapshot on the same private filesystem.
				$this->remove_tree( $next );
				throw new \RuntimeException( 'The previous source snapshot could not be rotated.' );
			}
			if ( ! rename( $next, $active ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomically activate the validated snapshot on the same private filesystem.
				if ( is_dir( $previous ) ) {
					rename( $previous, $active ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Restore the prior snapshot if activation fails.
				}
				throw new \RuntimeException( 'The imported source snapshot could not be activated.' );
			}
			if ( is_dir( $previous ) ) {
				$this->remove_tree( $previous );
			}
		} catch ( \Throwable $exception ) {
			$this->remove_tree( $temp );
			$this->source_action_error( 'import_failed' );
		}
		$this->remove_tree( $temp );
		wp_safe_redirect( add_query_arg( 'staticberg_source_status', 'imported', menu_page_url( 'staticberg-export', false ) ) );
		exit;
	}

	/**
	 * Merges the linked snapshot or bootstraps one, then streams its validated source ZIP.
	 *
	 * @throws \RuntimeException When source merge or archive creation fails.
	 */
	public function download_source(): void {
		$this->authorize_source_action();
		$root = $this->private_source_root();
		$temp = $root . DIRECTORY_SEPARATOR . 'export-' . wp_generate_uuid4();
		try {
			if ( ! wp_mkdir_p( $temp ) ) {
				throw new \RuntimeException( 'Private source staging could not be created.' );
			}
			$source_id = get_option( 'staticberg_source_identity', '' );
			$active    = $root . DIRECTORY_SEPARATOR . 'active';
			$bootstrap = false;
			if ( is_string( $source_id ) && wp_is_uuid( $source_id, 4 ) ) {
				if ( ! is_dir( $active ) || ( new PortableSourceReader() )->read( $active )['configuration']['site']['id'] !== $source_id ) {
					throw new \RuntimeException( 'The linked source snapshot is not available in private admin storage; import its ZIP to enable admin export.' );
				}
				$source = $active;
			} else {
				$source    = $this->bootstrap_source( $temp );
				$bootstrap = true;
				if ( ! rename( $source, $active ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Keep the initial linked source available if later export steps fail.
					throw new \RuntimeException( 'The initial source snapshot could not be retained.' );
				}
				$source = $active;
			}
			$output = $temp . DIRECTORY_SEPARATOR . 'exported';
			( new PortableSourceExporter() )->export( $source, $output );
			if ( $bootstrap ) {
				// The first export creates the source records; importing that result establishes safe future merge baselines.
				$exported_source = ( new PortableSourceReader() )->read( $output );
				( new PortableSourceImporter() )->import( $exported_source, $output );
				$previous = $root . DIRECTORY_SEPARATOR . 'bootstrap-' . wp_generate_uuid4();
				if ( ! rename( $active, $previous ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Rotate the temporary bootstrap snapshot before publishing its completed source.
					throw new \RuntimeException( 'The initial source snapshot could not be updated.' );
				}
				if ( ! rename( $output, $active ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Retain the completed initial source beside future exports.
					rename( $previous, $active ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Restore the bootstrap snapshot if publication fails.
					throw new \RuntimeException( 'The initial source snapshot could not be retained.' );
				}
				$this->remove_tree( $previous );
			}
			$archive = $temp . DIRECTORY_SEPARATOR . 'staticberg-source.zip';
			( new PortableSourceArchive() )->create( $bootstrap ? $active : $output, $archive );
		} catch ( \Throwable $exception ) {
			$this->remove_tree( $temp );
			$this->source_action_error( 'export_failed' );
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="staticberg-source.zip"' );
		header( 'Content-Length: ' . (string) filesize( $archive ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Stream only the validated ZIP generated for this authorized request.
		readfile( $archive );
		$this->remove_tree( $temp );
		exit;
	}

	/**
	 * Creates an initial empty source, links it locally, and adopts supported published content.
	 *
	 * @param string $temporary_root Private request staging directory.
	 * @return string Bootstrap source directory.
	 */
	private function bootstrap_source( string $temporary_root ): string {
		$mapper = new \Staticberg\PortableSource\PortableIdMapper();
		foreach ( get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		) as $page_id ) {
			$mapper->get_or_create( (int) $page_id );
		}
		$theme      = wp_get_theme();
		$theme_path = get_theme_root( $theme->get_stylesheet() ) . DIRECTORY_SEPARATOR . $theme->get_stylesheet();
		$has_theme  = is_file( $theme_path . '/style.css' ) && is_file( $theme_path . '/templates/index.html' );
		$site       = array(
			'id'       => wp_generate_uuid4(),
			'title'    => (string) get_option( 'blogname', '' ),
			'language' => str_replace( '_', '-', (string) get_option( 'WPLANG', 'en_US' ) ),
			'timezone' => function_exists( 'wp_timezone_string' ) && '' !== wp_timezone_string() ? wp_timezone_string() : 'UTC',
			'tagline'  => (string) get_option( 'blogdescription', '' ),
			'settings' => array(
				'permalinkStructure' => (string) get_option( 'permalink_structure', '' ),
				'showOnFront'        => (string) get_option( 'show_on_front', 'posts' ),
				'postsPerPage'       => (int) get_option( 'posts_per_page', 10 ),
			),
		);
		foreach ( array(
			'page_on_front'  => 'frontPageId',
			'page_for_posts' => 'postsPageId',
		) as $option => $field ) {
			$page_id = (int) get_option( $option, 0 );
			if ( $page_id > 0 && 'publish' === get_post_status( $page_id ) ) {
				$site['settings'][ $field ] = get_post_meta( $page_id, '_staticberg_source_id', true );
			}
		}
		$config = array(
			'formatVersion' => 1,
			'site'          => $site,
		);
		if ( $has_theme ) {
			$config['theme'] = array( 'path' => 'themes/' . sanitize_file_name( $theme->get_stylesheet() ) );
		}
		$base = $temporary_root . DIRECTORY_SEPARATOR . 'bootstrap';
		( new PortableSourceWriter() )->write(
			$base,
			array(
				'configuration' => $config,
				'posts'         => array(),
				'pages'         => array(),
			),
			$has_theme ? $theme_path : null
		);
		$empty = ( new PortableSourceReader() )->read( $base );
		( new PortableSourceImporter() )->import( $empty, $base );
		foreach ( array( 'post', 'page' ) as $type ) {
			$items = get_posts(
				array(
					'post_type'      => $type,
					'post_status'    => 'publish',
					'posts_per_page' => -1,
					'fields'         => 'ids',
				)
			);
			foreach ( $items as $id ) {
				$mapper->get_or_create( (int) $id );
			}
		}
		return $base;
	}

	/** Checks capability and nonce for source archive actions. */
	private function authorize_source_action(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage portable sources.', 'staticberg' ), '', array( 'response' => 403 ) );
		}
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'staticberg_source_action' ) ) {
			wp_die( esc_html__( 'Your security token has expired. Refresh the page and try again.', 'staticberg' ), '', array( 'response' => 403 ) );
		}
	}

	/** Returns a private source directory outside the WordPress document root. */
	private function private_source_root(): string {
		$base = defined( 'STATICBERG_PRIVATE_DIR' )
			? (string) STATICBERG_PRIVATE_DIR
			: dirname( untrailingslashit( ABSPATH ) ) . DIRECTORY_SEPARATOR . 'staticberg-private';
		$root = $base . DIRECTORY_SEPARATOR . 'sources' . DIRECTORY_SEPARATOR . substr( hash( 'sha256', untrailingslashit( ABSPATH ) ), 0, 20 );
		if ( ! is_dir( $root ) && ! wp_mkdir_p( $root ) ) {
			$this->source_action_error( 'storage' );
		}
		$document_root = realpath( ABSPATH );
		$storage_root  = realpath( $root );
		if ( false === $document_root || false === $storage_root || str_starts_with( $storage_root . DIRECTORY_SEPARATOR, rtrim( $document_root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR ) ) {
			$this->source_action_error( 'storage' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Verify this private snapshot directory is writable before use.
		if ( is_link( $root ) || ! is_dir( $root ) || ! is_writable( $root ) ) {
			$this->source_action_error( 'storage' );
		}
		// Restrict traversal of retained source content to the WordPress server account.
		chmod( $root, 0700 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Harden the private source directory outside the document root.
		return $root;
	}

	/**
	 * Redirects source actions with a translated, allowlisted error code.
	 *
	 * @param string $code Allowlisted source error code.
	 */
	private function source_action_error( string $code ): void {
		wp_safe_redirect( add_query_arg( 'staticberg_source_error', rawurlencode( $code ), menu_page_url( 'staticberg-export', false ) ) );
		exit;
	}

	/** Maps source-action query codes to safe translated UI messages. */
	private function get_source_error_message(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reads an allowlisted error display code only; no state change is performed.
		$code     = isset( $_GET['staticberg_source_error'] ) ? sanitize_key( wp_unslash( $_GET['staticberg_source_error'] ) ) : '';
		$messages = array(
			'upload'          => __( 'Choose a source ZIP to import.', 'staticberg' ),
			'invalid_archive' => __( 'The uploaded file must be a valid portable source ZIP.', 'staticberg' ),
			'import_failed'   => __( 'The source ZIP could not be imported. Check that it is valid and that workspace changes do not conflict.', 'staticberg' ),
			'export_failed'   => __( 'The portable source could not be exported. Check source validation and resolve any conflicting edits.', 'staticberg' ),
			'storage'         => __( 'Private source storage is unavailable. Check the server directory permissions.', 'staticberg' ),
		);
		return $messages[ $code ] ?? '';
	}

	/** Returns a translated source-action success message when the import redirect is present. */
	private function get_source_notice(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reads a fixed success display code only; no state change is performed.
		$status = isset( $_GET['staticberg_source_status'] ) ? sanitize_key( wp_unslash( $_GET['staticberg_source_status'] ) ) : '';
		return 'imported' === $status ? __( 'Portable source imported and retained for future exports.', 'staticberg' ) : '';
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
