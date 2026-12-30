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
	use RestEndpoints;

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
			return $this->refuse_while_building();
		}
		try {
			if ( BackgroundBuild::get_instance()->is_running() ) {
				return $this->refuse_while_building();
			}
			// A closed page must not stop an install or a swap of files halfway.
			ignore_user_abort( true );
			$data = $change();
		} catch ( SourceException $exception ) {
			return $this->refuse( $exception->get_error_code(), $this->describe_failure( $exception ), 422 );
		} finally {
			$lock->release();
		}

		return $this->respond_with( $data );
	}
}
