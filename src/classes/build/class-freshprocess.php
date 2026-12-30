<?php
/**
 * Runs Staticberg's own commands in new PHP processes.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Source\SourceException;

/**
 * Provides the import and build steps of {@see RepositoryBuilder}, which must not share its process.
 *
 * Each step changes stored state that the running process has already cached. A new process starts from the stored
 * state, like any later request. It needs WP-CLI.
 */
final class FreshProcess {
	/**
	 * Imports a source with `wp staticberg import`.
	 *
	 * The theme was just installed and activated in this process, which still holds WordPress's earlier cached
	 * "theme not found" for it; importing here would reject the theme's page templates.
	 *
	 * @param string $source_path Source directory or ZIP file.
	 * @throws SourceException With code `import_failed` and the command's own message.
	 */
	public function import( string $source_path ): void {
		$process = $this->run( 'staticberg import --yes --source=' . escapeshellarg( $source_path ) );
		if ( 0 !== $process->return_code ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text CLI diagnostic from the import command's error stream; never rendered as HTML.
			throw SourceException::create( 'import_failed', $this->describe_error( $process ) );
		}
	}

	/**
	 * Builds the site with `wp staticberg build`.
	 *
	 * Import changes the permalink structure and the category and tag bases. The importing process had already
	 * registered its taxonomies, so a build in it would plan archive routes with the old bases and miss the ones
	 * the site's own links use.
	 *
	 * @param string      $destination_url Public URL the site is published at.
	 * @param string      $output_dir      New directory for the site.
	 * @param string|null $request_url     Optional reachable WordPress endpoint for HTTP rendering.
	 * @return array{output_directory: string, asset_count: int, route_count: int, routes: list<string>, warnings: list<array{code: string, route: string, target?: string}>} Same shape as {@see BuildService::build()}.
	 * @throws RenderException With `build_failed` and the command's own message, or `invalid_manifest`.
	 */
	public function build( string $destination_url, string $output_dir, ?string $request_url ): array {
		// The caller validates the finished output itself, so that it can report every finding.
		$command = 'staticberg build --skip-validation --destination=' . escapeshellarg( $destination_url ) . ' --output=' . escapeshellarg( $output_dir );
		if ( null !== $request_url ) {
			$command .= ' --request-url=' . escapeshellarg( $request_url );
		}
		$process = $this->run( $command );
		if ( 0 !== $process->return_code ) {
			// The build command already removed its partial output and printed why on its error stream.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text CLI diagnostic from the build command's error stream; never rendered as HTML.
			throw new RenderException( 'build_failed', $this->describe_error( $process ) );
		}

		return ( new RepositoryBuilder() )->read_build_summary( $output_dir );
	}

	/**
	 * Runs a WP-CLI command in a new PHP process and captures its result without exiting.
	 *
	 * @param string $command Command line without the leading `wp`.
	 * @return object{return_code: int, stdout: string, stderr: string} The finished process.
	 */
	private function run( string $command ): object {
		return \WP_CLI::runcommand(
			$command,
			array(
				'launch'     => true,
				'return'     => 'all',
				'exit_error' => false,
			)
		);
	}

	/**
	 * Extracts the message of a failed process from its error stream.
	 *
	 * @param object $process The finished process, which has a `stderr` string.
	 * @return string The message without WP-CLI's `Error:` prefix.
	 */
	private function describe_error( object $process ): string {
		return (string) preg_replace( '/^Error:\s*/', '', trim( $process->stderr ) );
	}
}
