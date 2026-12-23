<?php
/**
 * Keeps admin exports from running on top of each other.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Traits\Singleton;

/**
 * A site-wide lock held while one export builds.
 *
 * A build keeps running after its browser or proxy stops waiting for it, so a disabled button alone cannot stop a
 * second one. The lock is core's database lock, which takes effect atomically across PHP processes.
 */
final class ExportLock {
	use Singleton;

	/** Lock name; core stores it in the option `staticberg_export.lock`. */
	private const NAME = 'staticberg_export';

	/** Seconds after which a lock left by a killed process is taken over. */
	private const EXPIRY = 15 * MINUTE_IN_SECONDS;

	/**
	 * Takes the lock if no other export holds it.
	 *
	 * @return bool Whether this request now holds the lock and must release it.
	 */
	public function acquire(): bool {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		return \WP_Upgrader::create_lock( self::NAME, self::EXPIRY );
	}

	/**
	 * Releases the lock taken by {@see self::acquire()}.
	 */
	public function release(): void {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		\WP_Upgrader::release_lock( self::NAME );
	}
}
