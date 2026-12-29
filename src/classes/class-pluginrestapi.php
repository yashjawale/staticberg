<?php
/**
 * REST endpoints for installing and updating a plugin from GitHub.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Source\PluginInstaller;
use Staticberg\Source\PluginUpdate;
use Staticberg\Source\SourceException;
use Staticberg\Traits\RunsWhileIdle;
use Staticberg\Traits\Singleton;

/**
 * Adapts {@see PluginInstaller} and {@see PluginUpdate} to the dashboard. WordPress's own screen already covers
 * its plugin directory.
 */
final class PluginRestApi {
	use Singleton;
	use RunsWhileIdle;

	/**
	 * Registers the endpoint.
	 */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the plugin install and update endpoints.
	 */
	public function register_routes(): void {
		$argument = array(
			'type'     => 'string',
			'required' => true,
		);
		register_rest_route(
			RestApi::NAMESPACE,
			'/plugins',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'install' ),
				'permission_callback' => array( $this, 'can_install' ),
				'args'                => array(
					'repository' => $argument,
					'release'    => $argument,
					'asset'      => array(
						'type'    => 'string',
						'default' => '',
					),
					'confirm'    => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		register_rest_route(
			RestApi::NAMESPACE,
			'/plugin-updates',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_updates' ),
					'permission_callback' => array( RestApi::get_instance(), 'can_build' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_install' ),
					'args'                => array(
						'slug'    => $argument,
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
	 * Tells whether the current user may put new plugin code on the site.
	 *
	 * @return bool True for administrators who may install and activate plugins.
	 */
	public function can_install(): bool {
		return current_user_can( 'manage_options' ) && current_user_can( 'install_plugins' ) && current_user_can( 'activate_plugins' );
	}

	/**
	 * Installs and activates a plugin from a release of a GitHub repository.
	 *
	 * @param \WP_REST_Request $request Request with `repository`, `release`, an optional `asset`, and `confirm`.
	 * @return \WP_REST_Response|\WP_Error The installed directory, or why nothing was installed.
	 */
	public function install( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		return $this->while_idle(
			static function () use ( $request ): array {
				// Addresses copied from a browser can end in a slash.
				$repository = rtrim( trim( $request['repository'] ), '/' );

				return ( new PluginInstaller() )->install_repository( $repository, trim( $request['release'] ), trim( $request['asset'] ), '', $request['confirm'] );
			}
		);
	}

	/**
	 * Says which active plugins have a newer version.
	 *
	 * @return \WP_REST_Response `updates`, `error` when GitHub could not be asked, and `canUpdate`.
	 */
	public function get_updates(): \WP_REST_Response {
		return new \WP_REST_Response(
			( new PluginUpdate() )->find() + array( 'canUpdate' => $this->can_install() ),
			200,
			array( 'Cache-Control' => 'no-store' )
		);
	}

	/**
	 * Updates one plugin.
	 *
	 * @param \WP_REST_Request $request Request with the `slug`, and the `release` and `assetId` the user confirmed.
	 * @return \WP_REST_Response|\WP_Error Empty result, or why the plugin was left as it was.
	 */
	public function update( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$result = $this->while_idle(
			static function () use ( $request ): array {
				( new PluginUpdate() )->apply( $request['slug'], $request['release'], $request['assetId'] );

				return array();
			}
		);
		// The installer's own message is about deleting the plugin, which an update should not need.
		if ( is_wp_error( $result ) && 'staticberg_plugin_conflict' === $result->get_error_code() ) {
			return new \WP_Error( 'staticberg_plugin_conflict', __( 'The plugin was not updated, because its folder holds files that updating would delete, such as a Git checkout.', 'staticberg' ), array( 'status' => 422 ) );
		}

		return $result;
	}

	/**
	 * Words a failure for the dashboard.
	 *
	 * @param SourceException $exception Why the install or update failed.
	 * @return string Message.
	 */
	private function describe_failure( SourceException $exception ): string {
		return $exception->get_screen_message();
	}
}
