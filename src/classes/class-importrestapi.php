<?php
/**
 * REST endpoints for loading an existing site into an empty WordPress.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Build\BackgroundBuild;
use Staticberg\Build\BuildStore;
use Staticberg\Build\RenderException;
use Staticberg\Source\ImportGuard;
use Staticberg\Source\ImportRecord;
use Staticberg\Source\PluginInstaller;
use Staticberg\Source\SourceException;
use Staticberg\Source\SourceImporter;
use Staticberg\Source\ThemeInstaller;
use Staticberg\Traits\Singleton;

/**
 * Adapts {@see ThemeInstaller}, {@see PluginInstaller}, and {@see SourceImporter} to the admin screen.
 *
 * An import takes three requests: uploading checks the source and changes nothing; installing its theme and
 * plugins is separate because their code only runs from the next request on; then the content is imported.
 * How the last step went is also stored, for a screen whose request was dropped or which was reloaded.
 */
final class ImportRestApi {
	use Singleton;

	/** Lock name; core stores it in the option `staticberg_import.lock`. */
	private const LOCK = 'staticberg_import';

	/** Seconds after which the lock of a killed request is ignored. */
	private const LOCK_EXPIRY = 30 * MINUTE_IN_SECONDS;

	/**
	 * Whether this request holds the lock.
	 *
	 * @var bool
	 */
	private bool $held = false;

	/**
	 * Registers the endpoints.
	 */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the import endpoints.
	 */
	public function register_routes(): void {
		$permission = array( $this, 'can_import' );
		$id         = array(
			'type'     => 'string',
			'required' => true,
			'pattern'  => '^[a-f0-9]{16}$',
		);
		$consent    = array(
			'type'    => 'boolean',
			'default' => false,
		);
		register_rest_route(
			RestApi::NAMESPACE,
			'/import',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_availability' ),
					'permission_callback' => $permission,
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'import' ),
					'permission_callback' => $permission,
					'args'                => array(
						'id'                  => $id,
						'removeSampleContent' => $consent,
					),
				),
			)
		);
		register_rest_route(
			RestApi::NAMESPACE,
			'/import/upload',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'upload' ),
					'permission_callback' => $permission,
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'discard' ),
					'permission_callback' => $permission,
				),
			)
		);
		register_rest_route(
			RestApi::NAMESPACE,
			'/import/theme',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'install_theme' ),
				'permission_callback' => $permission,
				'args'                => array(
					'id'                  => $id,
					'confirmTheme'        => $consent,
					'confirmPlugins'      => $consent,
					'removeSampleContent' => $consent,
				),
			)
		);
	}

	/**
	 * Tells whether the current user may import.
	 *
	 * @return bool True for administrators who may import.
	 */
	public function can_import(): bool {
		return current_user_can( 'manage_options' ) && current_user_can( 'import' );
	}

	/**
	 * Tells whether this site can take an import, if not why, and how the last one went.
	 *
	 * @return \WP_REST_Response State.
	 */
	public function get_availability(): \WP_REST_Response {
		$last  = $this->last_import();
		$state = array(
			'available'      => false,
			'reason'         => '',
			'sampleContent'  => false,
			'maxUploadBytes' => wp_max_upload_size(),
			'import'         => $last,
		);
		try {
			if ( 'running' === ( $last['status'] ?? '' ) ) {
				$state['reason'] = __( 'An import is running. Wait for it to finish.', 'staticberg' );
			} elseif ( $last['partial'] ?? false ) {
				$state['reason'] = ImportRecord::partial_message();
			} elseif ( $this->is_building() ) {
				$state['reason'] = __( 'A build is running. Import is possible once it has finished.', 'staticberg' );
			} else {
				$state['sampleContent'] = ( new ImportGuard() )->has_sample_content();
				$state['available']     = true;
			}
		} catch ( SourceException $exception ) {
			$state['reason'] = $this->message( $exception );
		}

		return new \WP_REST_Response( $state, 200, array( 'Cache-Control' => 'no-store' ) );
	}

	/**
	 * Keeps an uploaded source ZIP and describes what importing it would do. The site is not changed.
	 *
	 * @param \WP_REST_Request $request Multipart request with `file`.
	 * @return \WP_REST_Response|\WP_Error The upload's ID and contents, or why it was refused.
	 */
	public function upload( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$file = $request->get_file_params()['file'] ?? array();
		// PHP drops a body over `post_max_size` entirely, so a missing file usually means it was too large.
		if ( UPLOAD_ERR_OK !== ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new \WP_Error(
				'staticberg_upload_failed',
				/* translators: %s: size such as "64 MB". */
				sprintf( __( 'The file did not arrive. This server accepts uploads of up to %s.', 'staticberg' ), size_format( wp_max_upload_size() ) ),
				array( 'status' => 400 )
			);
		}

		return $this->locked(
			function () use ( $file ): array {
				// Refuses a site that cannot take an import before anything is stored.
				ImportRecord::assert_no_partial();
				$sample_content = ( new ImportGuard() )->has_sample_content();
				$store          = BuildStore::get_instance();
				$store->remove_imports();
				$id   = bin2hex( random_bytes( 8 ) );
				$path = $store->import_path( $id );
				$kept = false;
				try {
					// phpcs:ignore Generic.PHP.ForbiddenFunctions.Found -- wp_handle_upload() would publish the ZIP in the public uploads folder.
					if ( ! wp_mkdir_p( dirname( $path ) ) || ! move_uploaded_file( $file['tmp_name'], $path ) ) {
						throw SourceException::create( 'io_error', __( 'The uploaded file could not be saved. Check that the uploads folder is writable.', 'staticberg' ) );
					}
					$source  = ( new SourceImporter() )->check( $path );
					$theme   = ( new ThemeInstaller() )->plan( $source['theme'] );
					$plugins = ( new PluginInstaller() )->plan( $source['plugins'] );
					$kept    = true;
				} finally {
					// A source that cannot be imported is not worth keeping.
					if ( ! $kept ) {
						$store->remove_imports();
					}
				}

				return array(
					'id'            => $id,
					'title'         => $source['title'],
					'destination'   => $source['destination'],
					'replaces'      => $source['replaces'],
					'counts'        => $source['counts'],
					'theme'         => $theme,
					'plugins'       => $plugins,
					'sampleContent' => $sample_content,
				);
			}
		);
	}

	/**
	 * Deletes the uploaded source without importing it.
	 *
	 * @return \WP_REST_Response|\WP_Error Empty result.
	 */
	public function discard(): \WP_REST_Response|\WP_Error {
		return $this->locked(
			function (): array {
				BuildStore::get_instance()->remove_imports();

				return array();
			}
		);
	}

	/**
	 * Installs and activates the uploaded source's theme and plugins, or verifies the active ones.
	 *
	 * Nothing changes unless the import that follows is allowed too, including deleting sample content.
	 *
	 * @param \WP_REST_Request $request Request with `id`, `confirmTheme`, `confirmPlugins`, and `removeSampleContent`.
	 * @return \WP_REST_Response|\WP_Error What changed, or why nothing did.
	 */
	public function install_theme( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		return $this->locked(
			function () use ( $request ): array {
				ImportRecord::assert_no_partial();
				( new ImportGuard() )->assert_allowed( $request['removeSampleContent'] );
				$path      = $this->uploaded( $request['id'] );
				$installer = new PluginInstaller();
				$plugins   = ( new SourceImporter() )->check( $path )['plugins'];
				// Asked before the theme is installed, so that nothing changes without every consent.
				$changes = array_filter( $installer->plan( $plugins ), static fn( array $step ): bool => 'none' !== $step['change'] );
				if ( array() !== $changes && ! $request['confirmPlugins'] ) {
					throw SourceException::create( 'confirmation_required', __( 'Confirm installing the theme and plugins to continue.', 'staticberg' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Becomes a JSON error message, which the app renders as text.
				}
				// Downloads can outlast PHP's default time limit.
				ignore_user_abort( true );
				set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- A stopped install would leave the site half prepared.

				$theme = ( new ThemeInstaller() )->install( $path, $request['confirmTheme'] );

				return $theme + array( 'plugins' => $installer->install( $plugins, $request['confirmPlugins'] ) );
			}
		);
	}

	/**
	 * Imports the uploaded source, after its theme and plugins are active.
	 *
	 * @param \WP_REST_Request $request Request with `id` and `removeSampleContent`.
	 * @return \WP_REST_Response|\WP_Error Imported counts, or why the import failed.
	 */
	public function import( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$importer = new SourceImporter( static fn() => ImportRecord::mark_changing() );

		return $this->locked(
			function () use ( $request, $importer ): array {
				ImportRecord::assert_no_partial();
				$path = $this->uploaded( $request['id'] );
				ImportRecord::start( $request['id'] );
				// An import stopped halfway cannot resume, so neither a closed page nor PHP's default time limit should stop it.
				ignore_user_abort( true );
				set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- A partial import needs a site reset.
				try {
					$counts = $importer->import( $path, $request['removeSampleContent'] );
				} catch ( SourceException $exception ) {
					ImportRecord::fail( $this->failure_message( $exception, $importer ) );
					throw $exception;
				}
				ImportRecord::succeed();
				BuildStore::get_instance()->remove_imports();

				return array( 'counts' => $counts );
			},
			$importer
		);
	}

	/**
	 * Runs one import operation alone, and turns its failures into REST errors.
	 *
	 * @param \Closure            $operation Returns the response data.
	 * @param SourceImporter|null $importer  Importer the operation uses, to tell whether a failure left the site changed.
	 * @return \WP_REST_Response|\WP_Error Result of the operation.
	 */
	private function locked( \Closure $operation, ?SourceImporter $importer = null ): \WP_REST_Response|\WP_Error {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		if ( $this->is_building() ) {
			return new \WP_Error( 'staticberg_build_running', __( 'A build is running. Try again once it has finished.', 'staticberg' ), array( 'status' => 409 ) );
		}
		if ( ! \WP_Upgrader::create_lock( self::LOCK, self::LOCK_EXPIRY ) ) {
			return new \WP_Error( 'staticberg_import_running', __( 'Another import step is running. Wait for it to finish.', 'staticberg' ), array( 'status' => 409 ) );
		}
		$this->held = true;
		// A fatal error or time limit skips the `finally` below, and must not block retries until the lock expires.
		register_shutdown_function( array( $this, 'release' ) );
		try {
			return new \WP_REST_Response( $operation(), 200, array( 'Cache-Control' => 'no-store' ) );
		} catch ( SourceException $exception ) {
			$partial = 'partial_import' === $exception->get_error_code() || ( null !== $importer && $importer->has_changed_site() );
			$status  = array(
				'forbidden'              => 403,
				'site_not_empty'         => 409,
				'sample_content_present' => 409,
				'confirmation_required'  => 409,
				'partial_import'         => 409,
				'no_upload'              => 404,
			);

			return new \WP_Error(
				'staticberg_' . $exception->get_error_code(),
				$this->failure_message( $exception, $importer ),
				array(
					'status'  => $status[ $exception->get_error_code() ] ?? 422,
					'partial' => $partial,
				)
			);
		} catch ( RenderException $exception ) {
			return new \WP_Error( 'staticberg_' . $exception->get_error_code(), __( 'A private location for the upload could not be created. Check that the uploads folder is writable.', 'staticberg' ), array( 'status' => 500 ) );
		} finally {
			$this->release();
		}
	}

	/**
	 * Words a failure, saying when it left the site to be reset.
	 *
	 * @param SourceException     $exception Failure.
	 * @param SourceImporter|null $importer  Importer that failed, if the step was an import.
	 * @return string Translated message.
	 */
	private function failure_message( SourceException $exception, ?SourceImporter $importer ): string {
		$message = $this->message( $exception );
		if ( null !== $importer && $importer->has_changed_site() ) {
			$message .= ' ' . __( 'The site now holds part of the source. Reset it before importing again.', 'staticberg' );
		}

		return $message;
	}

	/**
	 * Describes the last import, telling one that still runs from one whose request was stopped.
	 *
	 * @return array{id: string, status: string, partial: bool, message: string}|null Its state, or null before any import.
	 */
	private function last_import(): ?array {
		$record = ImportRecord::find();
		if ( null === $record ) {
			return null;
		}
		$status = $record['status'];
		// Every step holds the lock while it runs and releases it however it ends.
		if ( 'running' === $status && (int) get_option( self::LOCK . '.lock' ) <= time() - self::LOCK_EXPIRY ) {
			// It may have finished between the two reads.
			$record = ImportRecord::find();
			$status = 'running' === $record['status'] ? 'interrupted' : $record['status'];
		}

		return array(
			'id'      => $record['id'],
			'status'  => $status,
			'partial' => $record['changed'] && ( 'failed' === $status || 'interrupted' === $status ),
			'message' => $record['message'],
		);
	}

	/**
	 * Releases the lock if this request holds it.
	 */
	public function release(): void {
		if ( ! $this->held ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		\WP_Upgrader::release_lock( self::LOCK );
		$this->held = false;
	}

	/**
	 * Returns the kept upload.
	 *
	 * @param string $id Upload ID.
	 * @return string Path of the ZIP.
	 * @throws SourceException With code `no_upload` when it was discarded or replaced.
	 */
	private function uploaded( string $id ): string {
		$path = BuildStore::get_instance()->import_path( $id );
		if ( ! is_file( $path ) ) {
			throw SourceException::create( 'no_upload', __( 'The uploaded file is gone. Choose it again.', 'staticberg' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Becomes a JSON error message, which the app renders as text.
		}

		return $path;
	}

	/**
	 * Tells whether a build is running, which an import would change the site under.
	 *
	 * @return bool True while one runs.
	 */
	private function is_building(): bool {
		return 'running' === ( BackgroundBuild::get_instance()->status()['status'] ?? '' );
	}

	/**
	 * Words a failure for the screen, replacing messages that point to CLI commands.
	 *
	 * @param SourceException $exception Failure.
	 * @return string Translated message.
	 */
	private function message( SourceException $exception ): string {
		$messages = array(
			'forbidden'             => __( 'Your account may not import this site. Importing needs an administrator who may post unfiltered HTML and, for new themes or plugins, install them.', 'staticberg' ),
			'theme_conflict'        => __( 'A different version of the source’s theme is already installed. Update or delete it under Appearance → Themes, then try again.', 'staticberg' ),
			'confirmation_required' => __( 'Confirm installing the theme and plugins to continue.', 'staticberg' ),
		);
		if ( isset( $messages[ $exception->get_error_code() ] ) ) {
			return $messages[ $exception->get_error_code() ];
		}
		// Without a path it is about the site's records, which the guard lists by internal post type for the CLI.
		if ( 'site_not_empty' === $exception->get_error_code() && '' === $exception->get_source_path() ) {
			return __( 'This site already has content, so a source cannot be imported into it. Import needs a new or reset WordPress site.', 'staticberg' );
		}

		return $exception->get_screen_message();
	}
}
