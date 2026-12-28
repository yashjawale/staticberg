<?php
/**
 * REST endpoint for installing a plugin from GitHub.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Build\BackgroundBuild;
use Staticberg\Build\BuildLock;
use Staticberg\Source\GitHubTags;
use Staticberg\Source\PluginInstaller;
use Staticberg\Source\SourceException;
use Staticberg\Traits\Singleton;

/**
 * Adapts {@see PluginInstaller} to the dashboard. WordPress's own screen already covers its plugin directory.
 */
final class PluginRestApi {
	use Singleton;

	/**
	 * Registers the endpoint.
	 */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the plugin install endpoint.
	 */
	public function register_routes(): void {
		$text = array(
			'type'    => 'string',
			'default' => '',
		);
		register_rest_route(
			RestApi::NAMESPACE,
			'/plugins',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'install' ),
				'permission_callback' => array( $this, 'can_install' ),
				'args'                => array(
					'repository'   => array(
						'type'     => 'string',
						'required' => true,
					),
					'ref'          => array(
						'type'     => 'string',
						'required' => true,
					),
					'subdirectory' => $text,
					'confirm'      => array(
						'type'    => 'boolean',
						'default' => false,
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
	 * Installs and activates a plugin from a tag or commit of a GitHub repository.
	 *
	 * @param \WP_REST_Request $request Request with `repository`, `ref` (a tag or a full commit SHA), an optional `subdirectory`, and `confirm`.
	 * @return \WP_REST_Response|\WP_Error The installed directory, or why nothing was installed.
	 */
	public function install( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		// A build renders with the active plugins, so none is added while one runs or takes a step.
		$lock = BuildLock::get_instance();
		if ( ! $lock->acquire() ) {
			return $this->busy();
		}
		try {
			if ( 'running' === ( BackgroundBuild::get_instance()->status()['status'] ?? '' ) ) {
				return $this->busy();
			}
			// A closed page must not stop an install halfway.
			ignore_user_abort( true );
			// Addresses copied from a browser can end in a slash.
			$repository = rtrim( trim( $request['repository'] ), '/' );
			$ref        = trim( $request['ref'] );
			$is_commit  = 1 === preg_match( '/^[0-9a-f]{40}$/D', $ref );
			$commit     = $is_commit ? $ref : ( new GitHubTags() )->resolve( $repository, $ref );
			$result     = ( new PluginInstaller() )->install_repository( $repository, $commit, trim( $request['subdirectory'], " \t\n\r/" ), '', $request['confirm'], $is_commit ? '' : $ref );
		} catch ( SourceException $exception ) {
			return new \WP_Error( 'staticberg_' . $exception->get_error_code(), $exception->get_screen_message(), array( 'status' => 422 ) );
		} finally {
			$lock->release();
		}

		return new \WP_REST_Response( $result, 200, array( 'Cache-Control' => 'no-store' ) );
	}

	/**
	 * Words the refusal while a build uses the site.
	 *
	 * @return \WP_Error Conflict.
	 */
	private function busy(): \WP_Error {
		return new \WP_Error( 'staticberg_build_running', __( 'A build is running. Try again once it has finished.', 'staticberg' ), array( 'status' => 409 ) );
	}
}
