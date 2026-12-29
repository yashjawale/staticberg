<?php
/**
 * REST endpoints for installing and updating a plugin from GitHub.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Build\BackgroundBuild;
use Staticberg\Build\BuildLock;
use Staticberg\Source\GitHubTags;
use Staticberg\Source\PluginInstaller;
use Staticberg\Source\PluginUpdate;
use Staticberg\Source\SourceException;
use Staticberg\Traits\Singleton;

/**
 * Adapts {@see PluginInstaller} and {@see PluginUpdate} to the dashboard. WordPress's own screen already covers
 * its plugin directory.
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
	 * Registers the plugin install and update endpoints.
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

		$argument = array(
			'type'     => 'string',
			'required' => true,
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
						'slug'   => $argument,
						'ref'    => $argument,
						'commit' => $argument,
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
		return $this->while_idle(
			static function () use ( $request ): array {
				// Addresses copied from a browser can end in a slash.
				$repository = rtrim( trim( $request['repository'] ), '/' );
				$ref        = trim( $request['ref'] );
				$is_commit  = 1 === preg_match( '/^[0-9a-f]{40}$/D', $ref );
				$commit     = $is_commit ? $ref : ( new GitHubTags() )->resolve( $repository, $ref );

				return ( new PluginInstaller() )->install_repository( $repository, $commit, trim( $request['subdirectory'], " \t\n\r/" ), '', $request['confirm'], $is_commit ? '' : $ref );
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
	 * @param \WP_REST_Request $request Request with the `slug`, and the `ref` and `commit` the user confirmed.
	 * @return \WP_REST_Response|\WP_Error Empty result, or why the plugin was left as it was.
	 */
	public function update( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$result = $this->while_idle(
			static function () use ( $request ): array {
				( new PluginUpdate() )->apply( $request['slug'], $request['ref'], $request['commit'] );

				return array();
			}
		);
		// The installer's own message is about deleting the plugin, which an update should not need.
		if ( is_wp_error( $result ) && 'staticberg_plugin_conflict' === $result->get_error_code() ) {
			return new \WP_Error( 'staticberg_plugin_conflict', __( 'The plugin was not updated, because its files were changed on this site or it holds extra files, such as a Git checkout. Updating would delete them.', 'staticberg' ), array( 'status' => 422 ) );
		}

		return $result;
	}

	/**
	 * Changes plugin files while no build uses them.
	 *
	 * @param \Closure $change Changes the plugins and returns the response data.
	 * @return \WP_REST_Response|\WP_Error The data, or why nothing changed.
	 */
	private function while_idle( \Closure $change ): \WP_REST_Response|\WP_Error {
		// A build renders with the active plugins, so none changes while one runs or takes a step.
		$lock = BuildLock::get_instance();
		if ( ! $lock->acquire() ) {
			return $this->busy();
		}
		try {
			if ( 'running' === ( BackgroundBuild::get_instance()->status()['status'] ?? '' ) ) {
				return $this->busy();
			}
			// A closed page must not stop an install or a swap of files halfway.
			ignore_user_abort( true );
			$data = $change();
		} catch ( SourceException $exception ) {
			return new \WP_Error( 'staticberg_' . $exception->get_error_code(), $exception->get_screen_message(), array( 'status' => 422 ) );
		} finally {
			$lock->release();
		}

		return new \WP_REST_Response( $data, 200, array( 'Cache-Control' => 'no-store' ) );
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
