<?php
/**
 * Shared guard for REST endpoints that change theme or plugin files.
 *
 * @package Staticberg\Traits
 */

namespace Staticberg\Traits;

use Staticberg\Build\BackgroundBuild;
use Staticberg\Build\BuildLock;
use Staticberg\Source\SourceException;

/**
 * Runs a change only while no build uses the site, and answers with its result.
 */
trait RunsWhileIdle {
	/**
	 * Words a failure for the dashboard.
	 *
	 * @param SourceException $exception Why the change failed.
	 * @return string Message.
	 */
	abstract private function describe_failure( SourceException $exception ): string;

	/**
	 * Changes theme or plugin files while no build uses them.
	 *
	 * @param \Closure $change Makes the change and returns the response data.
	 * @return \WP_REST_Response|\WP_Error The data, or why nothing changed.
	 */
	private function while_idle( \Closure $change ): \WP_REST_Response|\WP_Error {
		// A build renders with the theme's and plugins' files, so none changes while one runs or takes a step.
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
			return new \WP_Error( 'staticberg_' . $exception->get_error_code(), $this->describe_failure( $exception ), array( 'status' => 422 ) );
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
