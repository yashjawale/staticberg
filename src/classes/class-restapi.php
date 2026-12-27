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
use Staticberg\Source\DocsPostType;
use Staticberg\Traits\Singleton;

/**
 * Lets an administrator start, follow, cancel, and download a build.
 *
 * Every endpoint needs `manage_options`. WordPress authenticates a logged-in browser only with a valid REST
 * nonce, so a request without one is treated as a visitor's and refused.
 */
final class RestApi {
	use Singleton;

	/** Namespace of the endpoints. */
	public const NAMESPACE = 'staticberg/v1';

	/** Changes listed at most; the total is reported separately. */
	private const LISTED_CHANGES = 20;

	/** Response header that marks a response whose body is a file to send. */
	public const FILE_HEADER = 'X-Staticberg-File';

	/**
	 * Registers the endpoints.
	 */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_pre_serve_request', array( $this, 'send_file' ), 10, 2 );
	}

	/**
	 * Registers the build endpoints.
	 */
	public function register_routes(): void {
		$permission = array( $this, 'can_build' );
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
	 * Tells whether the current user may run and download builds.
	 *
	 * @return bool True for administrators.
	 */
	public function can_build(): bool {
		return current_user_can( 'manage_options' );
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

			return new \WP_Error( 'staticberg_' . $exception->get_error_code(), $this->error_message( $exception->get_error_code() ), array( 'status' => $status[ $exception->get_error_code() ] ?? 500 ) );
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
				return new \WP_Error( 'staticberg_invalid_destination_url', $this->error_message( 'invalid_destination_url' ), array( 'status' => 400 ) );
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
			return new \WP_Error( 'staticberg_no_build', __( 'There is no finished build to download.', 'staticberg' ), array( 'status' => 404 ) );
		}

		return new \WP_REST_Response(
			$store->archive_path( (string) $build['id'] ),
			200,
			array( self::FILE_HEADER => 'staticberg-website.zip' )
		);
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
		// The path comes only from download() above; the header marks that response.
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
		$build = BuildStore::get_instance()->last_build();
		if ( null !== $job ) {
			$job['message']  = 'failed' === $job['status'] ? $this->error_message( (string) ( $job['errorCode'] ?? '' ) ) : '';
			$job['problems'] = $this->present_problems( (array) ( $job['problems'] ?? array() ) );
		}
		if ( null !== $build ) {
			// The snapshot is only for comparing; the app gets the differences. A running build replaces them anyway.
			unset( $build['snapshot'] );
			$changes           = 'running' === ( $job['status'] ?? '' ) ? array() : BackgroundBuild::get_instance()->changes();
			$build['changes']  = array(
				'total' => count( $changes ),
				'items' => array_map(
					static fn( array $change ): array => BuildDiagnostics::describe_change( $change ) + array( 'time' => $change['time'] ),
					array_slice( $changes, 0, self::LISTED_CHANGES )
				),
			);
			$build['problems'] = $this->present_problems( (array) $build['problems'] );
			// Plain links cannot send the nonce header, so it travels in the address.
			$build['downloadUrl'] = add_query_arg( '_wpnonce', wp_create_nonce( 'wp_rest' ), rest_url( self::NAMESPACE . '/build/download' ) );
		}

		return new \WP_REST_Response(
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
			),
			200,
			array( 'Cache-Control' => 'no-store' )
		);
	}

	/**
	 * Words grouped problems and adds edit links the current user may use.
	 *
	 * @param list<array<string, mixed>> $groups Stored groups.
	 * @return list<array<string, mixed>> Problems for the app.
	 */
	private function present_problems( array $groups ): array {
		$problems = array();
		foreach ( $groups as $group ) {
			$location = $group['location'] ?? null;
			$address  = '/' . preg_replace( '#(^|/)index\.html$#', '$1', (string) ( $group['routes'][0] ?? '' ) );
			$place    = null === $location ? $address : $this->place_name( $location );
			$edit_url = null === $location ? '' : $this->edit_url( $location );

			$problems[] = BuildDiagnostics::describe_problem( $group, $place ) + array(
				'category'  => $group['category'],
				'code'      => $group['code'],
				'target'    => $group['target'],
				'pages'     => array_map( static fn( string $route ): string => '/' . preg_replace( '#(^|/)index\.html$#', '$1', $route ), $group['routes'] ),
				'pageCount' => $group['count'],
				'editUrl'   => $edit_url,
				'editLabel' => '' === $edit_url ? '' : $this->edit_label( (string) $location['type'] ),
				'note'      => DocsPostType::NAME === ( $location['type'] ?? '' ) ? __( 'This page comes from a Markdown file. Fix it in your repository and import again.', 'staticberg' ) : '',
			);
		}

		return $problems;
	}

	/**
	 * Names what a problem is in.
	 *
	 * @param array{type: string, title: string} $location Location from the problem locator.
	 * @return string Translated name.
	 */
	private function place_name( array $location ): string {
		$formats = array(
			/* translators: %s: template name. */
			'wp_template'      => __( 'The “%s” template', 'staticberg' ),
			/* translators: %s: template part name. */
			'wp_template_part' => __( 'The “%s” template part', 'staticberg' ),
			/* translators: %s: menu name. */
			'wp_navigation'    => __( 'The “%s” menu', 'staticberg' ),
			/* translators: %s: pattern name. */
			'wp_block'         => __( 'The “%s” pattern', 'staticberg' ),
		);

		/* translators: %s: title of a post or page. */
		return sprintf( $formats[ $location['type'] ] ?? __( '“%s”', 'staticberg' ), $location['title'] );
	}

	/**
	 * Links to the editor of a location.
	 *
	 * @param array{type: string, id: int|string} $location Location from the problem locator.
	 * @return string Admin URL, or an empty string when the user may not edit it.
	 */
	private function edit_url( array $location ): string {
		if ( in_array( $location['type'], array( 'wp_template', 'wp_template_part' ), true ) ) {
			// A template from the theme's files has no post to link to, so build core's editor link from its ID.
			return current_user_can( 'edit_theme_options' )
				? admin_url( sprintf( get_post_type_object( $location['type'] )->_edit_link, $location['type'], rawurlencode( (string) $location['id'] ) ) )
				: '';
		}

		return (string) get_edit_post_link( (int) $location['id'], 'raw' );
	}

	/**
	 * Labels an edit link.
	 *
	 * @param string $type Location type.
	 * @return string Translated label.
	 */
	private function edit_label( string $type ): string {
		return match ( $type ) {
			'wp_template'      => __( 'Edit template', 'staticberg' ),
			'wp_template_part' => __( 'Edit template part', 'staticberg' ),
			'wp_navigation'    => __( 'Edit menu', 'staticberg' ),
			'wp_block'         => __( 'Edit pattern', 'staticberg' ),
			default            => __( 'Edit content', 'staticberg' ),
		};
	}

	/**
	 * Words why a build did not start or did not finish.
	 *
	 * @param string $code Stable error code.
	 * @return string Translated message.
	 */
	private function error_message( string $code ): string {
		$messages = array(
			'invalid_destination_url'    => __( 'Enter an HTTP or HTTPS address without spaces, a user name, a password, "?", or "#".', 'staticberg' ),
			'build_running'              => __( 'A build is already running. Wait for it to finish, or cancel it.', 'staticberg' ),
			'temporary_directory'        => __( 'A private build location could not be created. Check that the uploads folder is writable.', 'staticberg' ),
			'invalid_output_path'        => __( 'A private build location could not be created. Check that the uploads folder is writable.', 'staticberg' ),
			'problems'                   => __( 'The build has problems, so it cannot be downloaded.', 'staticberg' ),
			'abandoned'                  => __( 'The build made no progress for a day and was removed. Build again.', 'staticberg' ),
			'step_failed'                => __( 'The same step of the build failed three times, probably because the server ran out of time or memory. Check the server’s error log.', 'staticberg' ),
			'state_lost'                 => __( 'The files of the build disappeared. Build again.', 'staticberg' ),
			'output_io_failed'           => __( 'The build could not write its files. Check the free disk space and the uploads folder.', 'staticberg' ),
			'search_indexer_unavailable' => __( 'Search is on, but Pagefind, the program that indexes the site, cannot be run on this server. Install it, turn search off under Settings, or build with GitHub Actions.', 'staticberg' ),
			'search_index_failed'        => __( 'The search index could not be created. Check the server’s error log, or turn search off under Settings.', 'staticberg' ),
			'search_route_collision'     => __( 'A page uses an address that search needs (/search/, /pagefind/, or /staticberg-search/). Change that page’s address, or turn search off.', 'staticberg' ),
			'zip_failed'                 => __( 'The ZIP file could not be created. Check the free disk space.', 'staticberg' ),
			'route_collision'            => __( 'Two pages would be written to the same file. Change one page’s address.', 'staticberg' ),
			'protected_front_page'       => __( 'The front page is password protected, so the site has no home page to publish. Remove its password, or choose another front page.', 'staticberg' ),
		);

		return $messages[ $code ] ?? __( 'The build could not be completed. Check that the site’s pages load, then build again.', 'staticberg' );
	}
}
