<?php
/**
 * REST endpoints of the admin screen.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Build\BackgroundBuild;
use Staticberg\Build\BuildDiagnostics;
use Staticberg\Build\BuildScheduler;
use Staticberg\Build\BuildStore;
use Staticberg\Build\RenderException;
use Staticberg\Build\SearchIndexer;
use Staticberg\Build\SiteSearch;
use Staticberg\Build\UrlParser;
use Staticberg\Traits\RestEndpoints;
use Staticberg\Traits\Singleton;

/**
 * Lets an administrator start, follow, cancel, and download a build.
 */
final class BuildRestApi {
	use Singleton;
	use RestEndpoints;

	/** Changes listed at most; the total is reported separately. */
	private const LISTED_CHANGES = 20;

	/**
	 * Hooks the endpoints into WordPress, with the filter that sends every controller's files.
	 */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_pre_serve_request', array( $this, 'send_file' ), 10, 2 );
	}

	/**
	 * Registers the build endpoints.
	 */
	public function register_routes(): void {
		$permission = array( $this, 'can_manage' );
		register_rest_route(
			self::NAMESPACE,
			'/build',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_status' ),
					'permission_callback' => $permission,
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'start' ),
					'permission_callback' => $permission,
					'args'                => array(
						'destinationUrl' => array( 'type' => 'string' ),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'cancel' ),
					'permission_callback' => $permission,
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/settings',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'save_settings' ),
				'permission_callback' => $permission,
				'args'                => array(
					'destinationUrl' => array( 'type' => 'string' ),
					'search'         => array( 'type' => 'boolean' ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/build/advance',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'advance' ),
				'permission_callback' => $permission,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/build/download',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'download' ),
				'permission_callback' => $permission,
			)
		);
	}

	/**
	 * Returns the current or latest build and the last successful one.
	 *
	 * @return \WP_REST_Response State.
	 */
	public function get_status(): \WP_REST_Response {
		return $this->respond( BackgroundBuild::get_instance()->status() );
	}

	/**
	 * Starts a build.
	 *
	 * @param \WP_REST_Request $request Request with an optional `destinationUrl`; the saved one otherwise.
	 * @return \WP_REST_Response|\WP_Error State, or why the build did not start.
	 */
	public function start( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			// Validated as entered: esc_url_raw() would turn any text into an http address.
			$job = BackgroundBuild::get_instance()->start( trim( (string) ( $request['destinationUrl'] ?? BuildStore::get_instance()->destination_url() ) ) );
		} catch ( RenderException $exception ) {
			$status = array(
				'invalid_destination_url' => 400,
				'build_running'           => 409,
			);

			return $this->refuse( $exception->get_error_code(), ( new BuildPresenter() )->error_message( $exception->get_error_code() ), $status[ $exception->get_error_code() ] ?? 500 );
		}
		$scheduler = BuildScheduler::get_instance();
		$scheduler->schedule( (string) $job['id'] );
		$scheduler->spawn();

		return $this->respond( $job );
	}

	/**
	 * Saves settings without building; a setting the request leaves out keeps its value.
	 *
	 * @param \WP_REST_Request $request Request with `destinationUrl`, `search`, or both.
	 * @return \WP_REST_Response|\WP_Error State, or why the URL was refused.
	 */
	public function save_settings( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( isset( $request['destinationUrl'] ) ) {
			$url = trim( (string) $request['destinationUrl'] );
			if ( ! UrlParser::is_destination( $url ) ) {
				return $this->refuse( 'invalid_destination_url', ( new BuildPresenter() )->error_message( 'invalid_destination_url' ), 400 );
			}
			BuildStore::get_instance()->save_destination_url( $url );
		}
		if ( isset( $request['search'] ) ) {
			SiteSearch::set_enabled( (bool) $request['search'] );
		}

		return $this->respond( BackgroundBuild::get_instance()->status() );
	}

	/**
	 * Runs the next step of the build, so it moves even where WP-Cron does not run.
	 *
	 * @return \WP_REST_Response State after the step.
	 */
	public function advance(): \WP_REST_Response {
		$worked   = false;
		$response = $this->respond( BackgroundBuild::get_instance()->advance( null, $worked ) );
		// Tells the screen whether to ask again at once or to leave another process to it.
		$response->set_data( array( 'worked' => $worked ) + $response->get_data() );

		return $response;
	}

	/**
	 * Cancels the running build.
	 *
	 * @return \WP_REST_Response State.
	 */
	public function cancel(): \WP_REST_Response {
		BackgroundBuild::get_instance()->cancel();

		return $this->respond( BackgroundBuild::get_instance()->status() );
	}

	/**
	 * Prepares the last successful build for download; {@see self::send_file()} streams it.
	 *
	 * @return \WP_REST_Response|\WP_Error File response, or an error without a build.
	 */
	public function download(): \WP_REST_Response|\WP_Error {
		$store = BuildStore::get_instance();
		$build = $store->last_build();
		if ( null === $build ) {
			return $this->refuse( 'no_build', __( 'There is no finished build to download.', 'staticberg' ), 404 );
		}

		return $this->file_response( $store->archive_path( (string) $build['id'] ), 'staticberg-website.zip' );
	}

	/**
	 * Streams a ZIP instead of encoding the response as JSON.
	 *
	 * @param bool              $served Whether the request was already served.
	 * @param \WP_HTTP_Response $result Response about to be sent.
	 * @return bool True once the file was sent.
	 */
	public function send_file( bool $served, \WP_HTTP_Response $result ): bool {
		$name = $result->get_headers()[ self::FILE_HEADER ] ?? '';
		// The path comes only from file_response(); the header marks that response.
		$path = $result->get_data();
		if ( $served || '' === $name || ! is_string( $path ) || ! is_file( $path ) ) {
			return $served;
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'Content-Length: ' . (string) filesize( $path ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streams a generated archive to the authorized download response.
		readfile( $path );

		return true;
	}

	/**
	 * Builds the state the admin app shows.
	 *
	 * @param array<string, mixed>|null $job Record of the current or latest build.
	 * @return \WP_REST_Response State.
	 */
	private function respond( ?array $job ): \WP_REST_Response {
		$build     = BuildStore::get_instance()->last_build();
		$presenter = new BuildPresenter();
		if ( null !== $job ) {
			$job['message']  = 'failed' === $job['status'] ? $presenter->error_message( (string) ( $job['errorCode'] ?? '' ) ) : '';
			$job['problems'] = $presenter->present_problems( (array) ( $job['problems'] ?? array() ) );
		}
		if ( null !== $build ) {
			// The snapshot is only for comparing; the app gets the differences. A running build replaces them anyway.
			unset( $build['snapshot'] );
			$changes              = 'running' === ( $job['status'] ?? '' ) ? array() : BackgroundBuild::get_instance()->changes();
			$build['changes']     = array(
				'total' => count( $changes ),
				'items' => array_map(
					static fn( array $change ): array => BuildDiagnostics::describe_change( $change ) + array( 'time' => $change['time'] ),
					array_slice( $changes, 0, self::LISTED_CHANGES )
				),
			);
			$build['problems']    = $presenter->present_problems( (array) $build['problems'] );
			$build['downloadUrl'] = $this->download_url( '/build/download' );
		}

		return $this->respond_with(
			array(
				'job'              => $job,
				'lastBuild'        => $build,
				'settings'         => array(
					'destinationUrl'  => BuildStore::get_instance()->destination_url(),
					'search'          => SiteSearch::is_enabled(),
					// Shown beside the setting, so a missing program is learned before a build fails.
					'searchAvailable' => ( new SearchIndexer() )->is_available(),
				),
				// Without WP-Cron only the open screen moves a build.
				'runsInBackground' => ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ),
			)
		);
	}
}
