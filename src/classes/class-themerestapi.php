<?php
/**
 * REST endpoints for updating a GitHub theme.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Build\BackgroundBuild;
use Staticberg\Build\BuildLock;
use Staticberg\Source\SourceException;
use Staticberg\Source\ThemeUpdate;
use Staticberg\Traits\Singleton;

/**
 * Adapts {@see ThemeUpdate} to the dashboard.
 */
final class ThemeRestApi {
	use Singleton;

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
		// A build renders with the theme's files, so they are not swapped while one runs or takes a step.
		$lock = BuildLock::get_instance();
		if ( ! $lock->acquire() ) {
			return $this->busy();
		}
		try {
			if ( 'running' === ( BackgroundBuild::get_instance()->status()['status'] ?? '' ) ) {
				return $this->busy();
			}
			// A closed page must not stop the swap of the old files for the new ones halfway.
			ignore_user_abort( true );
			( new ThemeUpdate() )->apply( $request['release'], $request['assetId'] );
		} catch ( SourceException $exception ) {
			// The installer's own message is about the command line.
			$message = 'theme_conflict' === $exception->get_error_code()
				? __( 'The theme was not updated, because its files were changed on this site or it holds extra files, such as a Git checkout. Updating would delete them.', 'staticberg' )
				: $exception->get_explanation();

			return new \WP_Error( 'staticberg_' . $exception->get_error_code(), $message, array( 'status' => 422 ) );
		} finally {
			$lock->release();
		}

		return new \WP_REST_Response( array(), 200, array( 'Cache-Control' => 'no-store' ) );
	}

	/**
	 * Words the refusal while a build uses the theme.
	 *
	 * @return \WP_Error Conflict.
	 */
	private function busy(): \WP_Error {
		return new \WP_Error( 'staticberg_build_running', __( 'A build is running. Try again once it has finished.', 'staticberg' ), array( 'status' => 409 ) );
	}
}
