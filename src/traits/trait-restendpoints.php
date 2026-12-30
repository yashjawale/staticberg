<?php
/**
 * What every REST controller of the admin screen shares.
 *
 * @package Staticberg\Traits
 */

namespace Staticberg\Traits;

/**
 * Registers a controller's routes and shapes its responses the same way everywhere.
 *
 * WordPress authenticates a logged-in browser only with a valid REST nonce, so a request without one is treated
 * as a visitor's and refused by the permission callbacks.
 */
trait RestEndpoints {
	/** Namespace of the endpoints. */
	private const NAMESPACE = 'staticberg/v1';

	/** Response header that marks a response whose body is a file to send; see {@see self::file_response()}. */
	private const FILE_HEADER = 'X-Staticberg-File';

	/** Definition of a request argument that must be sent. */
	private const REQUIRED_STRING = array(
		'type'     => 'string',
		'required' => true,
	);

	/** Definition of a request argument that confirms something, and is refused unless sent. */
	private const CONSENT = array(
		'type'    => 'boolean',
		'default' => false,
	);

	/**
	 * Registers the controller's endpoints.
	 */
	abstract public function register_routes(): void;

	/**
	 * Hooks the endpoints into WordPress.
	 */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Tells whether the current user may use Staticberg: build, download, and change its settings.
	 *
	 * @return bool True for administrators.
	 */
	public function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Answers with data that must not be cached, since it describes the site as it is now.
	 *
	 * @param array<string, mixed> $data Response data.
	 * @return \WP_REST_Response Response.
	 */
	private function respond_with( array $data ): \WP_REST_Response {
		return new \WP_REST_Response( $data, 200, array( 'Cache-Control' => 'no-store' ) );
	}

	/**
	 * Answers with a file, which {@see \Staticberg\BuildRestApi::send_file()} streams.
	 *
	 * @param string $path Private path of the ZIP.
	 * @param string $name Name it is downloaded under.
	 * @return \WP_REST_Response Response.
	 */
	private function file_response( string $path, string $name ): \WP_REST_Response {
		return new \WP_REST_Response( $path, 200, array( self::FILE_HEADER => $name ) );
	}

	/**
	 * Refuses a request.
	 *
	 * @param string               $code    Stable error code, without the plugin's prefix.
	 * @param string               $message Translated message.
	 * @param int                  $status  HTTP status.
	 * @param array<string, mixed> $data    Extra error data.
	 * @return \WP_Error Error.
	 */
	private function refuse( string $code, string $message, int $status, array $data = array() ): \WP_Error {
		return new \WP_Error( 'staticberg_' . $code, $message, array( 'status' => $status ) + $data );
	}

	/**
	 * Refuses a request because a build uses the site.
	 *
	 * @return \WP_Error Conflict.
	 */
	private function refuse_while_building(): \WP_Error {
		return $this->refuse( 'build_running', __( 'A build is running. Try again once it has finished.', 'staticberg' ), 409 );
	}

	/**
	 * Gets the address of a download endpoint for a plain link.
	 *
	 * @param string $route Route under the namespace.
	 * @return string URL. A link cannot send the nonce header, so the nonce travels in the address.
	 */
	private function download_url( string $route ): string {
		return add_query_arg( '_wpnonce', wp_create_nonce( 'wp_rest' ), rest_url( self::NAMESPACE . $route ) );
	}
}
