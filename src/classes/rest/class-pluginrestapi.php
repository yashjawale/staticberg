<?php
/**
 * REST endpoint for installing a plugin from GitHub.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Build\BackgroundBuild;
use Staticberg\Build\BuildLock;
use Staticberg\Source\PluginInstaller;
use Staticberg\Source\SourceException;
use Staticberg\Traits\RestEndpoints;
use Staticberg\Traits\Singleton;

/**
 * Adapts {@see PluginInstaller} to the dashboard. WordPress's own screens cover its plugin directory, and updates.
 */
final class PluginRestApi {
	use Singleton;
	use RestEndpoints;

	/**
	 * Registers the plugin install endpoint.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/plugins',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'install' ),
				'permission_callback' => array( $this, 'can_install' ),
				'args'                => array(
					'repository' => self::REQUIRED_STRING,
					'release'    => self::REQUIRED_STRING,
					'asset'      => array(
						'type'    => 'string',
						'default' => '',
					),
					'confirm'    => self::CONSENT,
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
		return $this->can_manage() && current_user_can( 'install_plugins' ) && current_user_can( 'activate_plugins' );
	}

	/**
	 * Installs and activates a plugin from a release of a GitHub repository.
	 *
	 * @param \WP_REST_Request $request Request with `repository`, `release`, an optional `asset`, and `confirm`.
	 * @return \WP_REST_Response|\WP_Error The installed directory, or why nothing was installed.
	 */
	public function install( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		// A build renders with the plugins' files, so none changes while one runs or takes a step.
		$lock = BuildLock::get_instance();
		if ( ! $lock->acquire() ) {
			return $this->refuse_while_building();
		}
		try {
			if ( BackgroundBuild::get_instance()->is_running() ) {
				return $this->refuse_while_building();
			}
			// A closed page must not stop an install halfway.
			ignore_user_abort( true );
			// Addresses copied from a browser can end in a slash.
			$repository = rtrim( trim( $request['repository'] ), '/' );
			$result     = ( new PluginInstaller() )->install_repository( $repository, trim( $request['release'] ), trim( $request['asset'] ), '', $request['confirm'] );
		} catch ( SourceException $exception ) {
			return $this->refuse( $exception->get_error_code(), $exception->get_screen_message(), 422 );
		} finally {
			$lock->release();
		}

		return $this->respond_with( $result );
	}
}
