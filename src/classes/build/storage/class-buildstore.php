<?php
/**
 * Keeps admin builds and the records that describe them.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Source\SourceException;
use Staticberg\Source\SourceFilesystem;
use Staticberg\Traits\Singleton;

/**
 * Owns the files of a running build and the last successful one, in the {@see PrivateDirectory}, and the options
 * that describe them.
 */
final class BuildStore {
	use Singleton;

	/** Option holding the public record of the current or latest build. */
	public const JOB_OPTION = 'staticberg_build_job';

	/** Option holding the record of the last successful build. */
	public const LAST_OPTION = 'staticberg_last_build';

	/** Option holding the public URL the site is published at. */
	public const DESTINATION_OPTION = 'staticberg_destination_url';

	/**
	 * Returns the working directory of one build.
	 *
	 * @param string $id Build ID.
	 * @return string Absolute path; it may not exist.
	 */
	public function job_directory( string $id ): string {
		return PrivateDirectory::path() . '/jobs/' . PrivateDirectory::safe_id( $id );
	}

	/**
	 * Returns where one successful build's ZIP is kept.
	 *
	 * @param string $id Build ID.
	 * @return string Absolute path; it may not exist.
	 */
	public function archive_path( string $id ): string {
		return PrivateDirectory::path() . '/builds/' . PrivateDirectory::safe_id( $id ) . '.zip';
	}

	/**
	 * Returns the saved public URL of the site.
	 *
	 * @return string URL, or an empty string before one was entered.
	 */
	public function destination_url(): string {
		return (string) get_option( self::DESTINATION_OPTION, '' );
	}

	/**
	 * Saves the public URL of the site.
	 *
	 * @param string $destination_url A valid public URL.
	 */
	public function save_destination_url( string $destination_url ): void {
		update_option( self::DESTINATION_OPTION, $destination_url, false );
	}

	/**
	 * Reads the site snapshot taken when a running build started.
	 *
	 * @param string $id Build ID.
	 * @return array<string, array{hash: string, kind: string, title: string, time: int}> Snapshot, empty when missing.
	 */
	public function read_snapshot( string $id ): array {
		return PrivateDirectory::read_json( $this->job_directory( $id ) . '/snapshot.json' ) ?? array();
	}

	/**
	 * Keeps the snapshot of a starting build until it succeeds.
	 *
	 * @param string                                                                     $id       Build ID.
	 * @param array<string, array{hash: string, kind: string, title: string, time: int}> $snapshot Snapshot.
	 */
	public function write_snapshot( string $id, array $snapshot ): void {
		SourceFilesystem::write_file( $this->job_directory( $id ) . '/snapshot.json', (string) wp_json_encode( $snapshot ) );
	}

	/**
	 * Reads the public record of the current or latest build.
	 *
	 * @return array<string, mixed>|null Record, or null when nothing has been built.
	 */
	public function job(): ?array {
		// Another process may have changed it since this one last read it.
		wp_cache_delete( self::JOB_OPTION, 'options' );
		$job = get_option( self::JOB_OPTION );

		return is_array( $job ) && isset( $job['id'], $job['status'] ) ? $job : null;
	}

	/**
	 * Saves the public record of a build.
	 *
	 * @param array<string, mixed> $job Record with at least `id` and `status`.
	 */
	public function save_job( array $job ): void {
		update_option( self::JOB_OPTION, $job, false );
	}

	/**
	 * Reads the record of the last successful build whose ZIP still exists.
	 *
	 * @return array<string, mixed>|null Record, or null without a downloadable build.
	 */
	public function last_build(): ?array {
		$build = get_option( self::LAST_OPTION );

		return is_array( $build ) && isset( $build['id'] ) && is_file( $this->archive_path( (string) $build['id'] ) ) ? $build : null;
	}

	/**
	 * Makes a finished build the one that is kept, and removes the one before it.
	 *
	 * @param array<string, mixed> $build Record with the `id` of a ZIP already in place.
	 */
	public function replace_last_build( array $build ): void {
		update_option( self::LAST_OPTION, $build, false );
		foreach ( (array) glob( PrivateDirectory::path() . '/builds/*.zip' ) as $archive ) {
			if ( basename( (string) $archive, '.zip' ) !== $build['id'] ) {
				wp_delete_file( (string) $archive );
			}
		}
	}

	/**
	 * Reads the working state of a running build.
	 *
	 * @param string $id Build ID.
	 * @return array<string, mixed>|null State, or null when it is missing or damaged.
	 */
	public function read_state( string $id ): ?array {
		return PrivateDirectory::read_json( $this->job_directory( $id ) . '/state.json' );
	}

	/**
	 * Saves the working state of a build, replacing the previous one in a single rename.
	 *
	 * @param string               $id    Build ID.
	 * @param array<string, mixed> $state State.
	 * @throws RenderException With `output_io_failed` when it cannot be saved.
	 */
	public function write_state( string $id, array $state ): void {
		$path = $this->job_directory( $id ) . '/state.json';
		$json = wp_json_encode( $state );
		if ( false === $json ) {
			throw new RenderException( 'output_io_failed', 'The build state could not be encoded.' );
		}
		try {
			SourceFilesystem::write_file( $path . '.new', $json );
		} catch ( SourceException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Chained cause; the admin never renders exception text.
			throw new RenderException( 'output_io_failed', 'The build state could not be saved.', $exception );
		}
		// SourceFilesystem::rename() refuses to replace a file, and replacing it atomically is the point here.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic replacement of a private state file; WP_Filesystem does not guarantee one.
		if ( ! rename( $path . '.new', $path ) ) {
			throw new RenderException( 'output_io_failed', 'The build state could not be saved.' );
		}
	}

	/**
	 * Asks the process running a build to stop.
	 *
	 * A file rather than an option, so a long-running step sees it without its cached options getting in the way.
	 *
	 * @param string $id Build ID.
	 */
	public function request_cancel( string $id ): void {
		if ( is_dir( $this->job_directory( $id ) ) ) {
			SourceFilesystem::write_file( $this->job_directory( $id ) . '/cancel', '' );
		}
	}

	/**
	 * Tells whether a build was asked to stop.
	 *
	 * @param string $id Build ID.
	 * @return bool True after {@see self::request_cancel()}.
	 */
	public function is_cancel_requested( string $id ): bool {
		$path = $this->job_directory( $id ) . '/cancel';
		clearstatcache( true, $path );

		return is_file( $path );
	}

	/**
	 * Removes the working files of every build: finished, cancelled, failed, and abandoned ones leave nothing.
	 */
	public function remove_job_files(): void {
		SourceFilesystem::remove_tree( PrivateDirectory::path() . '/jobs' );
	}

	/**
	 * Removes the private directory and every record, for uninstall.
	 */
	public function remove_all(): void {
		PrivateDirectory::remove();
		delete_option( self::JOB_OPTION );
		delete_option( self::LAST_OPTION );
		delete_option( self::DESTINATION_OPTION );
	}
}
