<?php
/**
 * Concurrent retained-snapshot publication regression check.
 *
 * @package Staticberg\Tests
 */

use Staticberg\PortableSource\PortableSourceStorage;
use Staticberg\PortableSource\PortableSourceWriter;

/**
 * Starts independent writers together and verifies the active snapshot remains a complete winner.
 *
 * @param array<string, mixed>  $source Portable source fixture.
 * @param string                $public_root Source public-file directory.
 * @param string                $temporary_root Test-owned temporary root.
 * @param PortableSourceStorage $storage Shared snapshot store under test.
 * @throws RuntimeException When a concurrent snapshot worker fails.
 */
function staticberg_source_import_test_concurrent_snapshots( array $source, string $public_root, string $temporary_root, PortableSourceStorage $storage ): void {
	if ( ! function_exists( 'proc_open' ) ) {
		return;
	}
	$sources = array();
	foreach ( array( 'Concurrent source A', 'Concurrent source B' ) as $index => $marker ) {
		$source_path = $temporary_root . '/concurrent-source-' . $index;
		( new PortableSourceWriter() )->write( $source_path, $source, null, $public_root );
		file_put_contents( $source_path . '/public/snapshot-marker.txt', $marker ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Give each snapshot writer a distinct test marker.
		$sources[] = $source_path;
	}
	$gate_path    = $temporary_root . '/snapshot-store-gate';
	$ready_prefix = $temporary_root . '/snapshot-store-ready-';
	$worker_path  = $temporary_root . '/snapshot-store-worker.php';
	$worker_code  = <<<'PHP'
<?php
define( 'STATICBERG_PRIVATE_DIR', $argv[4] );
require $argv[5];
file_put_contents( $argv[3], 'ready' );
$deadline = microtime( true ) + 10;
while ( ! file_exists( $argv[2] ) && microtime( true ) < $deadline ) {
	usleep( 10000 );
}
try {
	( new \Staticberg\PortableSource\PortableSourceStorage() )->store( $argv[1] );
	exit( 0 );
} catch ( \Throwable $exception ) {
	fwrite( STDERR, $exception->getMessage() );
	exit( 1 );
}
PHP;
	file_put_contents( $worker_path, $worker_code ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create the isolated process entry point for this concurrency test.
	$workers = array();
	foreach ( $sources as $index => $source_path ) {
		$pipes   = array();
		$process = proc_open( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Independent processes are required because wp-env does not provide pcntl_fork.
			array( PHP_BINARY, $worker_path, $source_path, $gate_path, $ready_prefix . $index, STATICBERG_PRIVATE_DIR, ABSPATH . 'wp-load.php' ),
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		if ( ! is_resource( $process ) ) {
			throw new RuntimeException( 'A concurrent snapshot worker could not be started.' );
		}
		$workers[] = array(
			'process' => $process,
			'pipes'   => $pipes,
		);
	}
	$deadline = microtime( true ) + 10;
	while ( ( ! file_exists( $ready_prefix . '0' ) || ! file_exists( $ready_prefix . '1' ) ) && microtime( true ) < $deadline ) {
		usleep( 10000 );
	}
	file_put_contents( $gate_path, 'go' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Release both concurrent snapshot writers together.
	foreach ( $workers as $worker ) {
		fclose( $worker['pipes'][0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the unused worker input pipe.
		$output = stream_get_contents( $worker['pipes'][1] );
		$error  = stream_get_contents( $worker['pipes'][2] );
		fclose( $worker['pipes'][1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close worker output after reading it.
		fclose( $worker['pipes'][2] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close worker error output after reading it.
		$status = proc_close( $worker['process'] );
		staticberg_source_import_test_assert( 0 === $status, 'A concurrent snapshot writer failed: ' . $error . $output );
	}
	$winning_marker = file_get_contents( $storage->active_directory() . '/public/snapshot-marker.txt' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect the winning test snapshot.
	staticberg_source_import_test_assert( in_array( $winning_marker, array( 'Concurrent source A', 'Concurrent source B' ), true ), 'Concurrent snapshot writes left a partial or invalid active source.' );
}
