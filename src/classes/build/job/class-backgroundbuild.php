<?php
/**
 * Runs the admin's build in short steps: render, check, package.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Source\SourceFilesystem;
use Staticberg\Traits\Singleton;

/**
 * Owns the one build an admin can start, follow, and cancel.
 *
 * A build moves through `discover` and `render` ({@see BuildService}), then `validate`
 * ({@see OutputValidator}), then `package`. Each call to {@see self::advance()} runs units until its time
 * budget is spent and saves after every unit, so no request runs the whole build and a killed one resumes.
 */
final class BackgroundBuild {
	use Singleton;

	/**
	 * Seconds after which a step starts no further units. Requests through proxies and Playground are often
	 * abandoned after 25 or 30 seconds.
	 */
	public const BUDGET = 8.0;

	/** Largest budget a site may choose, to stay clear of those limits. */
	private const MAX_BUDGET = 20.0;

	/** Attempts at the same unit before the build fails rather than looping on a crash. */
	private const MAX_ATTEMPTS = 3;

	/** Seconds without progress after which a build counts as abandoned. */
	private const ABANDONED_AFTER = DAY_IN_SECONDS;

	/** Output files checked in one unit. */
	private const VALIDATE_BATCH = 20;

	/**
	 * Starts a build.
	 *
	 * Nothing is rendered yet: the first step does that, so this request stays short.
	 *
	 * @param string $destination_url Public URL the site is published at.
	 * @return array<string, mixed> The new build's record.
	 * @throws RenderException With `invalid_destination_url`, `build_running`, or `temporary_directory`.
	 */
	public function start( string $destination_url ): array {
		if ( ! UrlParser::is_destination( $destination_url ) ) {
			throw new RenderException( 'invalid_destination_url', 'The destination must be an absolute http or https URL.' );
		}
		$store = BuildStore::get_instance();
		$lock  = BuildLock::get_instance();
		$this->expire();
		if ( ! $lock->acquire() ) {
			throw new RenderException( 'build_running', 'A build is already running.' );
		}
		try {
			$job = $store->job();
			if ( $this->is_active( $job ) ) {
				throw new RenderException( 'build_running', 'A build is already running.' );
			}
			$store->remove_job_files();

			$id    = bin2hex( random_bytes( 8 ) );
			$build = BuildService::get_instance()->start( $destination_url, $store->job_directory( $id ) . '/site' );
			$job   = array(
				'id'             => $id,
				'status'         => 'running',
				'stage'          => 'discover',
				'done'           => 0,
				'total'          => 0,
				'current'        => '',
				'destinationUrl' => $destination_url,
				'startedAt'      => time(),
				'updatedAt'      => time(),
			);
			$store->write_state(
				$id,
				array(
					'build'    => $build->to_array(),
					'stage'    => 'build',
					'cursor'   => 0,
					'findings' => array(),
					'attempts' => 0,
				)
			);
			// Taken before anything is rendered, so an edit made while the build runs counts as newer than it.
			$store->write_snapshot( $id, ( new SiteSnapshot() )->take() );
			$store->save_destination_url( $destination_url );
			$store->save_job( $job );
		} finally {
			$lock->release();
		}

		return $job;
	}

	/**
	 * Lists what changed on the site since the last successful build.
	 *
	 * Reads all published content, so callers ask only when no build is running.
	 *
	 * @return list<array{change: string, kind: string, title: string, time: int}> Changes; empty without a build.
	 */
	public function changes(): array {
		$store = BuildStore::get_instance();
		$build = $store->last_build();
		if ( null === $build || empty( $build['snapshot'] ) ) {
			return array();
		}

		$changes = SiteChanges::between( $build['snapshot'], ( new SiteSnapshot() )->take() );
		if ( $store->destination_url() !== $build['destinationUrl'] ) {
			array_unshift(
				$changes,
				array(
					'change' => 'edited',
					'kind'   => 'address',
					'title'  => '',
					'time'   => 0,
				)
			);
		}

		return $changes;
	}

	/**
	 * Moves the running build forward.
	 *
	 * Does nothing while another process is doing so.
	 *
	 * @param float|null $budget Seconds after which no further unit starts; at least one unit always runs. Null uses the site's step budget.
	 * @param bool       $worked Set to whether this call ran the build, rather than finding it locked or over.
	 * @return array<string, mixed>|null The build's record, or null when nothing has been built.
	 */
	public function advance( ?float $budget = null, bool &$worked = false ): ?array {
		if ( null === $budget ) {
			/**
			 * Filters the seconds one step of an admin build may spend before it starts no further work.
			 *
			 * @param float $seconds Budget, 8 by default and at most 20.
			 */
			$budget = min( self::MAX_BUDGET, max( 0.0, (float) apply_filters( 'staticberg/step_seconds', self::BUDGET ) ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- The project's namespaced hook form.
		}
		$worked = false;
		$store  = BuildStore::get_instance();
		$lock   = BuildLock::get_instance();
		$job    = $store->job();
		if ( ! $this->is_active( $job ) || ! $lock->acquire() ) {
			return $job;
		}

		try {
			// Read again: the previous holder of the lock may have finished or cancelled it.
			$job = $store->job();
			if ( ! $this->is_active( $job ) ) {
				return $job;
			}
			$worked = true;
			$this->run_units( $job, microtime( true ) + $budget );
		} finally {
			$lock->release();
		}

		return $store->job();
	}

	/**
	 * Cancels the running build and removes its output.
	 *
	 * @return array<string, mixed>|null The build's record.
	 */
	public function cancel(): ?array {
		$store = BuildStore::get_instance();
		$lock  = BuildLock::get_instance();
		$job   = $store->job();
		if ( ! $this->is_active( $job ) ) {
			return $job;
		}
		$store->request_cancel( (string) $job['id'] );
		// While a step holds the lock, that step sees the request and cleans up itself.
		if ( $lock->acquire() ) {
			try {
				$job = $store->job();
				if ( $this->is_active( $job ) ) {
					$this->finish( $job, 'cancelled' );
				}
			} finally {
				$lock->release();
			}
		}

		return $store->job();
	}

	/**
	 * Returns the current or latest build, first giving up on one that nobody has advanced for a day.
	 *
	 * @return array<string, mixed>|null The build's record, with `cancelRequested` while running.
	 */
	public function status(): ?array {
		$this->expire();
		$store = BuildStore::get_instance();
		$job   = $store->job();
		if ( $this->is_active( $job ) ) {
			$job['cancelRequested'] = $store->is_cancel_requested( (string) $job['id'] );
		}

		return $job;
	}

	/**
	 * Tells whether a build is running, during which the site must not change.
	 *
	 * @return bool True while one runs.
	 */
	public function is_running(): bool {
		return $this->is_active( $this->status() );
	}

	/**
	 * Tells whether a record is of a build that has not ended.
	 *
	 * @param array<string, mixed>|null $job Record, or null when nothing has been built.
	 * @return bool True for a running build.
	 */
	private function is_active( ?array $job ): bool {
		return 'running' === ( $job['status'] ?? '' );
	}

	/**
	 * Fails a build that has not moved for a day, so its output does not stay around.
	 */
	private function expire(): void {
		$store = BuildStore::get_instance();
		$lock  = BuildLock::get_instance();
		$job   = $store->job();
		if ( ! $this->is_active( $job ) || time() - (int) $job['updatedAt'] < self::ABANDONED_AFTER || ! $lock->acquire() ) {
			return;
		}
		try {
			$this->finish( $job, 'failed', 'abandoned' );
		} finally {
			$lock->release();
		}
	}

	/**
	 * Runs units until the deadline or the end of the build. The caller holds the lock.
	 *
	 * @param array<string, mixed> $job      Running build's record.
	 * @param float                $deadline Time after which no further unit starts.
	 */
	private function run_units( array $job, float $deadline ): void {
		$store = BuildStore::get_instance();
		$id    = (string) $job['id'];
		try {
			$state = $store->read_state( $id );
			if ( null === $state ) {
				$this->finish( $job, 'failed', 'state_lost' );
				return;
			}
			$build = BuildState::from_array( $state['build'] );
			do {
				if ( $store->is_cancel_requested( $id ) ) {
					$this->finish( $job, 'cancelled' );
					return;
				}
				if ( $state['attempts'] >= self::MAX_ATTEMPTS ) {
					$this->finish( $job, 'failed', 'step_failed' );
					return;
				}
				// Counted before the unit runs, so a unit that kills the process cannot be retried forever.
				++$state['attempts'];
				$state['build'] = $build->to_array();
				$store->write_state( $id, $state );

				$finished          = $this->run_unit( $job, $state, $build );
				$state['attempts'] = 0;
				if ( $finished ) {
					return;
				}
				$job = $this->describe_progress( $job, $state, $build );
				$store->save_job( $job );
			} while ( microtime( true ) < $deadline );

			$state['build'] = $build->to_array();
			$store->write_state( $id, $state );
		} catch ( RenderException $exception ) {
			$this->finish( $job, 'failed', $exception->get_error_code() );
		} catch ( \Throwable $exception ) {
			$this->finish( $job, 'failed', 'build_failed' );
		}
	}

	/**
	 * Does one unit of work of the current stage.
	 *
	 * @param array<string, mixed> $job   Running build's record.
	 * @param array<string, mixed> $state Working state, updated.
	 * @param BuildState           $build Render state, updated.
	 * @return bool True when the build ended.
	 * @throws RenderException When the build cannot continue.
	 */
	private function run_unit( array $job, array &$state, BuildState $build ): bool {
		return match ( $state['stage'] ) {
			'build'    => $this->run_build_unit( $state, $build ),
			'validate' => $this->run_validate_unit( $job, $state, $build ),
			default    => $this->run_package_unit( $job, $state, $build ),
		};
	}

	/**
	 * Discovers or renders one part of the site.
	 *
	 * @param array<string, mixed> $state Working state, updated.
	 * @param BuildState           $build Render state, updated.
	 * @return bool Always false, because checking the output comes next.
	 * @throws RenderException When the build cannot continue.
	 */
	private function run_build_unit( array &$state, BuildState $build ): bool {
		BuildService::get_instance()->advance( $build );
		if ( $build->is_done() ) {
			$state['stage'] = 'validate';
		}

		return false;
	}

	/**
	 * Checks one batch of output files, and ends a build that has problems.
	 *
	 * @param array<string, mixed> $job   Running build's record.
	 * @param array<string, mixed> $state Working state, updated.
	 * @param BuildState           $build Finished render state.
	 * @return bool True when problems ended the build.
	 * @throws RenderException When the output cannot be checked.
	 */
	private function run_validate_unit( array $job, array &$state, BuildState $build ): bool {
		$validator = new OutputValidator();
		$authoring = OutputValidator::origins( array( home_url( '/' ), $build->request_url ) );
		$paths     = $validator->prepare( $build->output_dir, $build->destination_url, $authoring );
		if ( 0 === $state['cursor'] ) {
			array_push( $state['findings'], ...$validator->find_missing_pages() );
		}
		foreach ( array_slice( $paths, $state['cursor'], self::VALIDATE_BATCH ) as $path ) {
			array_push( $state['findings'], ...$validator->validate_file( $path ) );
			++$state['cursor'];
		}
		$state['total'] = count( $paths );
		if ( $state['cursor'] < count( $paths ) ) {
			return false;
		}
		// A build with problems is reported and thrown away; only a clean one is packaged.
		$groups = ( new BuildResults() )->group( $build->warnings, $build->link_details, $build->failures, $state['findings'], $build->destination_url );
		if ( BuildResults::has_problems( $groups ) ) {
			$this->finish( $job, 'failed', 'problems', $this->locate( $groups, $build ) );
			return true;
		}
		$state['stage']  = 'package';
		$state['cursor'] = 0;
		return false;
	}

	/**
	 * Packages one batch of files, and finishes the build with the last one.
	 *
	 * @param array<string, mixed> $job   Running build's record.
	 * @param array<string, mixed> $state Working state, updated.
	 * @param BuildState           $build Finished render state.
	 * @return bool True when the build ended.
	 * @throws RenderException When the ZIP cannot be written.
	 */
	private function run_package_unit( array $job, array &$state, BuildState $build ): bool {
		$store   = BuildStore::get_instance();
		$archive = $store->job_directory( (string) $job['id'] ) . '/site.zip';
		$next    = OutputPackager::get_instance()->add_to_zip( $build->output_dir, $archive, $state['cursor'] );
		if ( null !== $next ) {
			$state['cursor'] = $next;
			return false;
		}

		$groups = $this->locate( ( new BuildResults() )->group( $build->warnings, $build->link_details, array(), array(), $build->destination_url ), $build );
		wp_mkdir_p( dirname( $store->archive_path( (string) $job['id'] ) ) );
		SourceFilesystem::rename( $archive, $store->archive_path( (string) $job['id'] ) );
		$store->replace_last_build(
			array(
				'id'             => $job['id'],
				'destinationUrl' => $job['destinationUrl'],
				'startedAt'      => $job['startedAt'],
				'finishedAt'     => time(),
				'pageCount'      => count( array_filter( array_column( $build->routes, 'path' ), static fn( string $path ): bool => str_ends_with( $path, '.html' ) && '404.html' !== $path && SiteSearch::ROUTE !== $path && ! str_starts_with( $path, 'feed/' ) ) ),
				'bytes'          => (int) filesize( $store->archive_path( (string) $job['id'] ) ),
				'routes'         => array_column( $build->routes, 'path' ),
				'warnings'       => $build->warnings,
				'problems'       => $groups,
				'snapshot'       => $store->read_snapshot( (string) $job['id'] ),
			)
		);
		$this->finish( $job, 'succeeded', '', $groups );

		return true;
	}

	/**
	 * Adds where each problem can be fixed.
	 *
	 * @param list<array<string, mixed>> $groups Grouped problems.
	 * @param BuildState                 $build  Render state, which knows what each page shows.
	 * @return list<array<string, mixed>> The groups with a `location` where one could be found.
	 */
	private function locate( array $groups, BuildState $build ): array {
		$locator = new ProblemLocator( $build->sources );
		foreach ( $groups as &$group ) {
			if ( BuildResults::ADJUSTED !== $group['category'] ) {
				$group['location'] = $locator->locate( $group );
			}
		}
		unset( $group );

		return $groups;
	}

	/**
	 * Updates the public record with how far the build is.
	 *
	 * @param array<string, mixed> $job   Running build's record.
	 * @param array<string, mixed> $state Working state.
	 * @param BuildState           $build Render state.
	 * @return array<string, mixed> Updated record.
	 */
	private function describe_progress( array $job, array $state, BuildState $build ): array {
		$stage   = 'build' !== $state['stage'] ? $state['stage'] : ( 'render' === $build->phase ? 'render' : 'discover' );
		$current = '';
		if ( 'render' === $stage && isset( $build->queue[ $build->next ] ) ) {
			$current = RoutePlanner::address( (string) $build->queue[ $build->next ]['path'] );
		}

		return array(
			'stage'     => $stage,
			'done'      => 'render' === $stage ? $build->next : ( 'validate' === $stage ? $state['cursor'] : 0 ),
			'total'     => 'render' === $stage ? count( $build->queue ) : ( 'validate' === $stage ? (int) ( $state['total'] ?? 0 ) : 0 ),
			'current'   => $current,
			'updatedAt' => time(),
		) + $job;
	}

	/**
	 * Ends a build and removes its working files. The caller holds the lock.
	 *
	 * @param array<string, mixed>       $job        Running build's record.
	 * @param string                     $status     `succeeded`, `failed`, or `cancelled`.
	 * @param string                     $error_code Why it failed.
	 * @param list<array<string, mixed>> $problems   Grouped problems.
	 */
	private function finish( array $job, string $status, string $error_code = '', array $problems = array() ): void {
		$store = BuildStore::get_instance();
		$store->remove_job_files();
		$store->save_job(
			array(
				'status'    => $status,
				'errorCode' => $error_code,
				'problems'  => $problems,
				'current'   => '',
				'updatedAt' => time(),
			) + $job
		);
		wp_clear_scheduled_hook( BuildScheduler::HOOK, array( $job['id'] ) );
	}
}
