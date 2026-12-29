<?php
/**
 * REST endpoints for updating a GitHub theme.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Source\SourceException;
use Staticberg\Source\ThemeUpdate;
use Staticberg\Traits\RunsWhileIdle;
use Staticberg\Traits\Singleton;

/**
 * Adapts {@see ThemeUpdate} to the dashboard.
 */
final class ThemeRestApi {
	use Singleton;
	use RunsWhileIdle;

	/**
	 * Registers the endpoints.
	 */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the theme update endpoints.
	 */
	public function register_routes(): void {
		$argument = array(
			'type'     => 'string',
			'required' => true,
		);
		register_rest_route(
			RestApi::NAMESPACE,
			'/theme-update',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_update' ),
					'permission_callback' => array( RestApi::get_instance(), 'can_build' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_update' ),
					'args'                => array(
						'release' => $argument,
						'assetId' => array(
							'type'     => 'integer',
							'required' => true,
						),
					),
				),
			)
		);
	}

	/**
	 * Tells whether the current user may put new theme code on the site.
	 *
	 * @return bool True for administrators who may install and switch themes.
	 */
	public function can_update(): bool {
		return current_user_can( 'manage_options' ) && current_user_can( 'install_themes' ) && current_user_can( 'switch_themes' );
	}

	/**
	 * Says whether the active theme has a newer version.
	 *
	 * @return \WP_REST_Response `update`, or null, and `error` when GitHub could not be asked.
	 */
	public function get_update(): \WP_REST_Response {
		$data = array(
			'update'    => null,
			'error'     => '',
			'canUpdate' => $this->can_update(),
		);
		try {
			$update = ( new ThemeUpdate() )->find();
			if ( null !== $update ) {
				$data['update'] = $update + array( 'name' => (string) wp_get_theme()->get( 'Name' ) );
			}
		} catch ( SourceException $exception ) {
			// Without the repository address in front, which the message does not need.
			$data['error'] = $exception->get_explanation();
		}

		return new \WP_REST_Response( $data, 200, array( 'Cache-Control' => 'no-store' ) );
	}

	/**
	 * Updates the active theme.
	 *
	 * @param \WP_REST_Request $request Request with the `release` and `assetId` the user confirmed.
	 * @return \WP_REST_Response|\WP_Error Empty result, or why the theme was left as it was.
	 */
	public function update( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$result = $this->while_idle(
			static function () use ( $request ): array {
				( new ThemeUpdate() )->apply( $request['release'], $request['assetId'] );

				return array();
			}
		);
		// The installer's own message is about the command line.
		if ( is_wp_error( $result ) && 'staticberg_theme_conflict' === $result->get_error_code() ) {
			return new \WP_Error( 'staticberg_theme_conflict', __( 'The theme was not updated, because its folder holds files that updating would delete, such as a Git checkout.', 'staticberg' ), array( 'status' => 422 ) );
		}

		return $result;
	}

	/**
	 * Words a failure for the dashboard.
	 *
	 * @param SourceException $exception Why the update failed.
	 * @return string Message, without the download address, which it does not need.
	 */
	private function describe_failure( SourceException $exception ): string {
		return $exception->get_explanation();
	}
}
