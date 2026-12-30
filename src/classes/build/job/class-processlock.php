<?php
/**
 * A site-wide lock that also survives a killed process.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Traits\Singleton;

/**
 * Makes one kind of work exclusive across PHP processes.
 *
 * It wraps core's database lock, which takes effect atomically. Each kind of work has its own subclass, which
 * names the lock and says how long one left behind by a killed process counts.
 */
abstract class ProcessLock {
	use Singleton;

	/** Lock name; core stores it in the option `<name>.lock`. */
	protected const NAME = '';

	/** Seconds after which a lock left by a killed process is taken over. */
	protected const EXPIRY = 0;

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

		if ( $this->held ) {
			return false;
		}
		$this->forget_cached();
		if ( ! \WP_Upgrader::create_lock( static::NAME, static::EXPIRY ) ) {
			return false;
		}
		$this->held = true;
		if ( ! $this->watched ) {
			// A fatal error or PHP's time limit skips the caller's release, and must not block others until the lock expires.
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

		\WP_Upgrader::release_lock( static::NAME );
		$this->held = false;
	}

	/**
	 * Tells whether any process holds the lock, without taking it.
	 *
	 * @return bool False also for a lock that has expired.
	 */
	public function is_active(): bool {
		$this->forget_cached();

		return (int) get_option( static::NAME . '.lock' ) > time() - static::EXPIRY;
	}

	/**
	 * Drops what the object cache holds for the lock's option, so the next read comes from the database.
	 *
	 * Core writes a new lock straight to the database. After an earlier release, the cache still lists the option as
	 * missing, and core leaves it listed when the value it then saves is unchanged. The lock would read as free, for
	 * every later request with a persistent object cache, and one left by a killed process could not be taken over.
	 */
	private function forget_cached(): void {
		$option  = static::NAME . '.lock';
		$missing = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $missing ) && isset( $missing[ $option ] ) ) {
			unset( $missing[ $option ] );
			wp_cache_set( 'notoptions', $missing, 'options' );
		}
		wp_cache_delete( $option, 'options' );
	}
}
