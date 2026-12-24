<?php
/**
 * Keeps admin builds from running on top of each other.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Traits\Singleton;

/**
 * A site-wide lock held while one build step, start, or cancellation runs.
 *
 * WP-Cron and the dashboard's progress requests both move a build forward, so a step needs to be exclusive
 * across PHP processes. The lock is core's database lock, which takes effect atomically.
 */
final class BuildLock {
	use Singleton;

	/** Lock name; core stores it in the option `staticberg_build.lock`. */
	private const NAME = 'staticberg_build';

	/**
	 * Seconds after which a lock left by a killed process is taken over. Longer than one step can take: its
	 * time budget plus one request's 30-second timeout.
	 */
	private const EXPIRY = 2 * MINUTE_IN_SECONDS;

	/**
	 * Whether this process holds the lock, for the shutdown handler.
	 *
	 * @var bool
	 */
	private bool $held = false;

	/**
	 * Whether the shutdown handler is registered.
	 *
	 * @var bool
	 */
	private bool $watched = false;

	/**
	 * Takes the lock if nothing else holds it.
	 *
	 * @return bool Whether this process now holds the lock and must release it.
	 */
	public function acquire(): bool {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		if ( $this->held || ! \WP_Upgrader::create_lock( self::NAME, self::EXPIRY ) ) {
			return false;
		}
		$this->held = true;
		if ( ! $this->watched ) {
			// A fatal error or PHP's time limit skips the caller's release, and must not stall the build until the lock expires.
			register_shutdown_function( array( $this, 'release' ) );
			$this->watched = true;
		}

		return true;
	}

	/**
	 * Releases the lock if this process holds it.
	 */
	public function release(): void {
		if ( ! $this->held ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		\WP_Upgrader::release_lock( self::NAME );
		$this->held = false;
	}
}
