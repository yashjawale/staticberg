<?php
/**
 * Keeps admin build files in a private place.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Source\SourceException;
use Staticberg\Source\SourceFilesystem;
use Staticberg\Traits\Singleton;

/**
 * Owns the directory that holds a running build and the last successful one, and the records that describe them.
 *
 * The directory is inside uploads, the one place a plugin can count on writing to. Its name carries a random
 * token and it refuses web requests, so its files are only reachable through the checked download endpoints.
 */
final class BuildStore {
	use Singleton;

	/** Option holding the random part of the directory name. */
	public const TOKEN_OPTION = 'staticberg_build_token';

	/** Option holding the public record of the current or latest build. */
	public const JOB_OPTION = 'staticberg_build_job';

	/** Option holding the record of the last successful build. */
	public const LAST_OPTION = 'staticberg_last_build';

	/** Option holding the public URL the site is published at. */
	public const DESTINATION_OPTION = 'staticberg_destination_url';

	/**
	 * Returns the private directory, creating it when needed.
	 *
	 * @return string Absolute path without a trailing slash.
	 * @throws RenderException With `temporary_directory` when it cannot be created.
	 */
	public function directory(): string {
		$token = (string) get_option( self::TOKEN_OPTION, '' );
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
			$token = bin2hex( random_bytes( 16 ) );
			update_option( self::TOKEN_OPTION, $token, false );
		}
		$directory = trailingslashit( wp_upload_dir( null, false )['basedir'] ) . 'staticberg-private-' . $token;
		if ( ! is_file( $directory . '/.htaccess' ) ) {
			try {
				// Apache honors the deny rule; other servers rely on the unguessable name and the empty index.
				SourceFilesystem::write_file( $directory . '/.htaccess', "Require all denied\n" );
				SourceFilesystem::write_file( $directory . '/index.php', "<?php\n// Silence is golden.\n" );
			} catch ( SourceException $exception ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Chained cause; the admin never renders exception text.
				throw new RenderException( 'temporary_directory', 'The private build directory could not be created.', $exception );
			}
		}

		return $directory;
	}

	/**
	 * Returns the working directory of one build.
	 *
	 * @param string $id Build ID.
	 * @return string Absolute path; it may not exist.
	 */
	public function job_directory( string $id ): string {
		return $this->directory() . '/jobs/' . $this->safe_id( $id );
	}

	/**
	 * Returns where one successful build's ZIP is kept.
	 *
	 * @param string $id Build ID.
	 * @return string Absolute path; it may not exist.
	 */
	public function archive_path( string $id ): string {
		return $this->directory() . '/builds/' . $this->safe_id( $id ) . '.zip';
	}

	/**
	 * Returns where a new source download is to be written.
	 *
	 * @return string Path of a ZIP that does not exist yet, inside an existing directory.
	 * @throws RenderException With `temporary_directory` when the directory cannot be created.
	 */
	public function new_source_path(): string {
		$directory = $this->directory() . '/source';
		if ( ! wp_mkdir_p( $directory ) ) {
			throw new RenderException( 'temporary_directory', 'The private source directory could not be created.' );
		}

		return $directory . '/' . bin2hex( random_bytes( 8 ) ) . '.zip';
	}

	/**
	 * Returns the kept source download.
	 *
	 * @return string|null Path of the ZIP, or null before one was made.
	 */
	public function source_path(): ?string {
		$archives = (array) glob( $this->directory() . '/source/*.zip' );

		return array() === $archives ? null : (string) $archives[0];
	}

	/**
	 * Keeps a new source download, with what its export reported, in place of any earlier one.
	 *
	 * @param string               $path    Path from {@see self::new_source_path()}, now written.
	 * @param array<string, mixed> $summary Counts and warnings of the export.
	 * @throws SourceException When the summary cannot be written; the new download is then removed.
	 */
	public function keep_source( string $path, array $summary ): void {
		$record = $this->summary_path( $path );
		try {
			SourceFilesystem::write_file( $record, (string) wp_json_encode( $summary ) );
		} catch ( SourceException $exception ) {
			// Without this, two downloads would be left and either one could be served.
			wp_delete_file( $path );
			throw $exception;
		}
		$directory = $this->directory() . '/source';
		foreach ( array_merge( (array) glob( $directory . '/*.zip' ), (array) glob( $directory . '/*.json' ) ) as $file ) {
			if ( ! in_array( basename( (string) $file ), array( basename( $path ), basename( $record ) ), true ) ) {
				wp_delete_file( (string) $file );
			}
		}
	}

	/**
	 * Returns what the export of the kept download reported.
	 *
	 * @return array<string, mixed>|null Counts and warnings, or null without a download or its record.
	 */
	public function source_summary(): ?array {
		$path = $this->source_path();
		if ( null === $path || ! is_file( $this->summary_path( $path ) ) ) {
			return null;
		}
		$summary = json_decode( SourceFilesystem::read_file( $this->summary_path( $path ) ), true );

		return is_array( $summary ) ? $summary : null;
	}

	/**
	 * Names the record kept beside a source download.
	 *
	 * @param string $path Path of the ZIP.
	 * @return string Path of its summary.
	 */
	private function summary_path( string $path ): string {
		return substr( $path, 0, -strlen( '.zip' ) ) . '.json';
	}

	/**
	 * Returns where an uploaded source is kept until it is imported or discarded.
	 *
	 * @param string $id Upload ID.
	 * @return string Absolute path; it may not exist.
	 * @throws RenderException With `invalid_output_path` or `temporary_directory`.
	 */
	public function import_path( string $id ): string {
		return $this->directory() . '/import/' . $this->safe_id( $id ) . '.zip';
	}

	/**
	 * Removes every uploaded source.
	 */
	public function remove_imports(): void {
		SourceFilesystem::remove_tree( $this->directory() . '/import' );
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
		$path     = $this->job_directory( $id ) . '/snapshot.json';
		$snapshot = is_file( $path ) ? json_decode( SourceFilesystem::read_file( $path ), true ) : null;

		return is_array( $snapshot ) ? $snapshot : array();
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
		foreach ( (array) glob( $this->directory() . '/builds/*.zip' ) as $archive ) {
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
		$path = $this->job_directory( $id ) . '/state.json';
		if ( ! is_file( $path ) ) {
			return null;
		}
		$state = json_decode( SourceFilesystem::read_file( $path ), true );

		return is_array( $state ) ? $state : null;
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
		SourceFilesystem::remove_tree( $this->directory() . '/jobs' );
	}

	/**
	 * Removes everything this class created, for uninstall.
	 */
	public function remove_all(): void {
		if ( '' !== (string) get_option( self::TOKEN_OPTION, '' ) ) {
			SourceFilesystem::remove_tree( $this->directory() );
		}
		delete_option( self::TOKEN_OPTION );
		delete_option( self::JOB_OPTION );
		delete_option( self::LAST_OPTION );
		delete_option( self::DESTINATION_OPTION );
	}

	/**
	 * Rejects an ID that could name a path outside the build directory.
	 *
	 * @param string $id Build ID.
	 * @return string The same ID.
	 * @throws RenderException With `invalid_output_path`.
	 */
	private function safe_id( string $id ): string {
		if ( ! preg_match( '/^[a-f0-9]+$/', $id ) ) {
			throw new RenderException( 'invalid_output_path', 'The build ID is invalid.' );
		}

		return $id;
	}
}
