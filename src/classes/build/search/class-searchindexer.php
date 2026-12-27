<?php
/**
 * Runs Pagefind over a finished static site.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Finds the Pagefind program and has it index an output directory. It needs no WordPress.
 *
 * The plugin neither bundles nor downloads Pagefind: the server's owner installs it, so no program arrives on a
 * site that its owner did not put there.
 */
final class SearchIndexer {
	/**
	 * Name of the constant or environment variable that gives the path of a Pagefind program.
	 */
	public const BINARY = 'STATICBERG_PAGEFIND';

	/**
	 * Program names looked for on the PATH; the extended release also splits Chinese and Japanese text into words.
	 */
	private const NAMES = array( 'pagefind_extended', 'pagefind' );

	/**
	 * Creates an indexer.
	 *
	 * @param int $timeout Seconds Pagefind may run before it is stopped.
	 */
	public function __construct( private int $timeout = 120 ) {}

	/**
	 * Finds a Pagefind program this server can run.
	 *
	 * The constant or environment variable wins, and a wrong one is an error rather than a reason to run some
	 * other copy. Without it the PATH is searched. There is deliberately no setting in the admin, which would let
	 * an administrator account run any program on the server.
	 *
	 * @return string Path of the program.
	 * @throws RenderException With `search_indexer_unavailable` when there is none, or programs cannot be run.
	 */
	public function binary(): string {
		if ( ! function_exists( 'proc_open' ) ) {
			throw new RenderException( 'search_indexer_unavailable', 'Search needs to run Pagefind, but this PHP does not allow running programs (proc_open).' );
		}
		$configured = defined( self::BINARY ) ? (string) constant( self::BINARY ) : (string) getenv( self::BINARY );
		foreach ( '' !== $configured ? array( $configured ) : $this->candidates() as $path ) {
			if ( is_file( $path ) && is_executable( $path ) ) {
				return $path;
			}
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text CLI diagnostic naming a constant.
		throw new RenderException( 'search_indexer_unavailable', 'Search is on, but no Pagefind program was found. Install Pagefind on the PATH, or set ' . self::BINARY . ' to the path of its executable.' );
	}

	/**
	 * Lists where Pagefind may be installed.
	 *
	 * @return list<string> Paths, which may not exist.
	 */
	private function candidates(): array {
		$paths = array();
		foreach ( explode( PATH_SEPARATOR, (string) getenv( 'PATH' ) ) as $directory ) {
			// A relative entry would be looked up in whatever directory PHP happens to be in.
			if ( 1 !== preg_match( '#^(?:/|[A-Za-z]:[\\\\/])#', $directory ) ) {
				continue;
			}
			foreach ( self::NAMES as $name ) {
				$paths[] = rtrim( $directory, '/\\' ) . '/' . $name . ( 'Windows' === PHP_OS_FAMILY ? '.exe' : '' );
			}
		}

		return $paths;
	}

	/**
	 * Tells whether a build here could index the site.
	 *
	 * @return bool True when {@see self::binary()} finds a program.
	 */
	public function is_available(): bool {
		try {
			$this->binary();
		} catch ( RenderException $exception ) {
			return false;
		}

		return true;
	}

	/**
	 * Indexes a site, writing the index and Pagefind's scripts into its `pagefind` directory.
	 *
	 * @param string $output_dir Finished output directory.
	 * @param string $binary     Path from {@see self::binary()}.
	 * @throws RenderException With `search_index_failed` when Pagefind fails or runs too long.
	 */
	public function index( string $output_dir, string $binary ): void {
		// A file rather than pipes: reading two pipes without deadlocking is not portable, and the output is only for errors.
		$log = tmpfile();
		if ( false === $log ) {
			throw new RenderException( 'search_index_failed', 'A temporary file for Pagefind could not be created.' );
		}
		try {
			// An argument list runs without a shell. The output directory holds only this build's files, so
			// Pagefind cannot pick up a configuration file somebody else left in the working directory.
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Pagefind is a native program; there is no PHP indexer.
			$process = proc_open(
				array( $binary, '--site', '.', '--output-subdir', SiteSearch::INDEX_DIRECTORY ),
				array(
					1 => $log,
					2 => $log,
				),
				$pipes,
				$output_dir
			);
			if ( ! is_resource( $process ) ) {
				throw new RenderException( 'search_index_failed', 'Pagefind could not be started.' );
			}
			$deadline = microtime( true ) + $this->timeout;
			$status   = proc_get_status( $process );
			while ( $status['running'] && microtime( true ) < $deadline ) {
				usleep( 20000 );
				$status = proc_get_status( $process );
			}
			if ( $status['running'] ) {
				proc_terminate( $process, 9 );
				proc_close( $process );
				throw new RenderException( 'search_index_failed', 'Pagefind did not finish in time.' );
			}
			proc_close( $process );
			if ( 0 !== $status['exitcode'] ) {
				rewind( $log );
				$output = trim( (string) stream_get_contents( $log ) );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text CLI diagnostic; the admin never renders exception text.
				throw new RenderException( 'search_index_failed', 'Pagefind failed: ' . substr( $output, -500 ) );
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the temporary process log.
			fclose( $log );
		}
	}
}
