<?php
/**
 * Keeps a background build moving through WP-Cron.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Traits\Singleton;

/**
 * Runs one build step per WP-Cron event and asks for the next one.
 *
 * WordPress only starts WP-Cron when someone visits the site, which on a quiet site would stall a build the
 * user has left. After each step the site therefore requests its own `wp-cron.php`, the same way a system
 * cron job would. A site with `DISABLE_WP_CRON` is left to its own schedule.
 */
final class BuildScheduler {
	use Singleton;

	/** Cron hook that runs one step. */
	public const HOOK = 'staticberg/build_step';

	/** Seconds after which a step that never finished is tried again; longer than the build lock. */
	private const RETRY_AFTER = 3 * MINUTE_IN_SECONDS;

	/** Seconds a step waits while another process is building. */
	public const LOCKED_PAUSE = 5;

	/**
	 * Registers the cron hook.
	 */
	public function init(): void {
		add_action( self::HOOK, array( $this, 'run_step' ) );
	}

	/**
	 * Schedules a step as soon as possible.
	 *
	 * @param string $id Build ID.
	 */
	public function schedule( string $id ): void {
		wp_clear_scheduled_hook( self::HOOK, array( $id ) );
		wp_schedule_single_event( time(), self::HOOK, array( $id ) );
	}

	/**
	 * Removes every scheduled step.
	 */
	public function unschedule(): void {
		wp_unschedule_hook( self::HOOK );
	}

	/**
	 * Runs one step of the build a cron event was scheduled for.
	 *
	 * @param string $id Build ID.
	 */
	public function run_step( string $id ): void {
		$builds = BackgroundBuild::get_instance();
		$job    = BuildStore::get_instance()->job();
		if ( null === $job || $job['id'] !== $id || 'running' !== $job['status'] ) {
			return;
		}
		// Scheduled first, so a process killed during the step does not end the chain.
		wp_schedule_single_event( time() + self::RETRY_AFTER, self::HOOK, array( $id ) );
		$worked = false;
		$job    = $builds->advance( null, $worked );
		// Another process, such as an open dashboard, holds the build. Without a pause the site would request its own
		// wp-cron.php back to back for as long as it does.
		if ( ! $worked && 'running' === ( $job['status'] ?? '' ) ) {
			sleep( self::LOCKED_PAUSE );
			// That process may have ended the build meanwhile. WordPress keeps the schedule it changed in this cache.
			wp_cache_delete( 'alloptions', 'options' );
			$job = BuildStore::get_instance()->job();
		}
		if ( null !== $job && $job['id'] === $id && 'running' === $job['status'] ) {
			$this->schedule( $id );
			// WP-Cron holds its own lock until this request ends, so ask for the next run after that.
			add_action( 'shutdown', array( $this, 'spawn' ) );
			return;
		}
		wp_clear_scheduled_hook( self::HOOK, array( $id ) );
	}

	/**
	 * Requests `wp-cron.php` without waiting for it.
	 */
	public function spawn(): void {
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			return;
		}
		// The same reachable endpoint the renderer uses, which in containers differs from the public URL.
		$endpoint = UrlParser::parse( Renderer::get_instance()->get_request_url() );
		$cron     = UrlParser::parse( site_url( 'wp-cron.php' ) );
		if ( ! is_array( $endpoint ) || empty( $endpoint['host'] ) || ! is_array( $cron ) ) {
			return;
		}
		wp_remote_post(
			UrlParser::origin( $endpoint, 'http' ) . UrlParser::path_and_query( $cron ),
			array(
				'timeout'   => 1,
				'blocking'  => false,
				'headers'   => array( 'Host' => UrlParser::authority( $cron ) ),
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own filter for requests a site makes to itself.
			)
		);
	}
}
