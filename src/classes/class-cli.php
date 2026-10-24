<?php
/**
 * Provides the WP-CLI static export command.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Traits\Singleton;

/**
 * Adapts WP-CLI arguments to the shared build service.
 */
final class CLI {
	use Singleton;

	/**
	 * Registers the export command when WP-CLI is available.
	 */
	public function init(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'staticberg build', array( $this, 'build' ) );
		}
	}

	/**
	 * Builds the static site into a new directory.
	 *
	 * ## OPTIONS
	 *
	 * --destination=<url>
	 * : Public destination URL, optionally with a project path prefix.
	 *
	 * --output=<directory>
	 * : New output directory. It must not already exist.
	 *
	 * [--request-url=<url>]
	 * : Optional reachable WordPress endpoint for HTTP rendering.
	 *
	 * ## EXAMPLES
	 *
	 *     wp staticberg build --destination=https://example.org/project/ --output=/tmp/staticberg-site
	 *
	 * @param string[]              $args Positional arguments (unused).
	 * @param array<string, string> $assoc_args Named command arguments.
	 */
	public function build( array $args, array $assoc_args ): void {
		$destination_url = $assoc_args['destination'] ?? '';
		$output_dir      = $assoc_args['output'] ?? '';
		$request_url     = $assoc_args['request-url'] ?? null;
		if ( '' === $destination_url || '' === $output_dir ) {
			\WP_CLI::error( __( 'Both --destination and --output are required.', 'staticberg' ) );
		}

		try {
			$result = BuildService::get_instance()->build( $destination_url, $output_dir, $request_url );
		} catch ( RenderException $exception ) {
			\WP_CLI::error( $exception->getMessage() );
			return;
		}

		\WP_CLI::success(
			sprintf(
				/* translators: 1: number of routes, 2: output directory. */
				__( 'Exported %1$d routes to %2$s.', 'staticberg' ),
				$result['route_count'],
				$result['output_directory']
			)
		);
	}
}
