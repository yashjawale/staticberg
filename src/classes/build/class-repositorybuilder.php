<?php
/**
 * Builds a static site from committed source in a fresh WordPress, for CI and other unattended runs.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Source\PluginInstaller;
use Staticberg\Source\SourceException;
use Staticberg\Source\SourceReader;
use Staticberg\Source\SourceFilesystem;
use Staticberg\Source\ThemeInstaller;

/**
 * Installs the declared theme and plugins, imports the source, runs the shared build, and validates what it wrote.
 *
 * This only sequences existing services, running the import and the build in new processes (see {@see self::build()}). It confirms the theme and plugin installation and the removal of WordPress's sample
 * content on the caller's behalf, so a caller must obtain that consent first; the CLI does so with `--yes`. It does
 * not touch a site that already has content, because import refuses one.
 */
final class RepositoryBuilder {
	/**
	 * Chooses the address a source is built for: the one given, else the one the source records.
	 *
	 * @param string $source_path Source directory, or a ZIP archive of one.
	 * @param string $override    Address given directly, or an empty string.
	 * @return string The address to build for.
	 * @throws SourceException With code `invalid_destination` when the address given is unusable, `destination_required` when neither gives one, or a source validation code when the source cannot be read.
	 */
	public function resolve_destination( string $source_path, string $override = '' ): string {
		return ( new SourceReader() )->resolve_destination( $source_path, $override );
	}

	/**
	 * Builds and validates a static site from a source.
	 *
	 * @param string      $source_path     Source directory, or a ZIP archive of one.
	 * @param string      $destination_url Public URL the site is published at, optionally with a project path prefix.
	 * @param string      $output_dir      New directory for the site; it must not exist.
	 * @param \Closure    $import_runner   Imports the source, `fn( string $source_path ): void`, deleting WordPress's sample content, and throws {@see SourceException} on failure. It must import in a new process; see the comment in the method.
	 * @param \Closure    $build_runner    Runs the build, `fn( string $destination_url, string $output_dir, ?string $request_url ): array`, and returns what {@see BuildService::build()} does. It must build in a new process; see the comment in the method.
	 * @param string|null $request_url     Optional reachable WordPress endpoint for HTTP rendering.
	 * @return array{environment: array<string, string>, theme: string, build: array<string, mixed>, findings: list<array{code: string, path: string, target: string}>} Everything the run did and found. A non-empty `findings` means the output must not be published.
	 * @throws RenderException When the destination or output path is unusable, or the build or validation cannot run; installing the theme or plugins, or importing the source, throws {@see SourceException}, which this does not catch.
	 */
	public function build( string $source_path, string $destination_url, string $output_dir, \Closure $import_runner, \Closure $build_runner, ?string $request_url = null ): array {
		$destination = UrlParser::parse( $destination_url );
		if ( ! is_array( $destination ) || ! in_array( $destination['scheme'] ?? '', array( 'http', 'https' ), true ) || empty( $destination['host'] ) ) {
			throw new RenderException( 'invalid_destination_url', 'The destination must be an absolute http or https URL.' );
		}
		// Refuse before installing or importing anything: a run that cannot write its output should leave the site untouched.
		if ( file_exists( $output_dir ) ) {
			throw new RenderException( 'invalid_output_path', 'The build output path must be a new directory.' );
		}

		$theme = ( new ThemeInstaller() )->install( $source_path, true );
		( new PluginInstaller() )->install_source( $source_path, true );
		// Installing the theme leaves this process holding the state from before it existed, for example WordPress's cached
		// "theme not found" for its slug, so an import here rejects the theme's page templates. The caller imports in a new
		// process, which starts from the stored state like any later request.
		$import_runner( $source_path );
		// Import also changes the permalink structure and category base, so a build in a process that registered its
		// taxonomies earlier would plan archives under the old bases. The build runs in a new process too.
		$build = $build_runner( $destination_url, $output_dir, $request_url );

		return array(
			'environment' => $this->get_environment(),
			'theme'       => $theme['slug'],
			'build'       => $build,
			'findings'    => BuildService::get_instance()->validate( $output_dir, $destination_url, $request_url ),
		);
	}

	/**
	 * Reads the summary of a finished build back from the manifest it wrote.
	 *
	 * Used when the build ran in another process and only left files behind.
	 *
	 * @param string $output_dir Completed output directory.
	 * @return array{output_directory: string, asset_count: int, route_count: int, routes: list<string>, warnings: list<array{code: string, route: string, target?: string}>} Same shape as {@see BuildService::build()}.
	 * @throws RenderException With `invalid_manifest` when the manifest is missing or malformed.
	 */
	public function read_build_summary( string $output_dir ): array {
		$path = trailingslashit( $output_dir ) . 'staticberg-manifest.json';
		try {
			$manifest = is_file( $path ) ? json_decode( SourceFilesystem::read_file( $path ), true, 16, JSON_THROW_ON_ERROR ) : null;
		} catch ( \JsonException | SourceException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Chained cause kept for diagnostics; exception text is plain-text CLI output, never HTML.
			throw new RenderException( 'invalid_manifest', 'The build manifest could not be read.', $exception );
		}
		if ( ! is_array( $manifest ) || ! is_array( $manifest['routes'] ?? null ) || ! is_array( $manifest['assets'] ?? null ) || ! is_array( $manifest['warnings'] ?? null ) ) {
			throw new RenderException( 'invalid_manifest', 'The build manifest is missing or incomplete.' );
		}

		return array(
			'output_directory' => $output_dir,
			'asset_count'      => count( $manifest['assets'] ),
			'route_count'      => count( $manifest['routes'] ),
			'routes'           => array_values( $manifest['routes'] ),
			'warnings'         => array_values( $manifest['warnings'] ),
		);
	}

	/**
	 * Identifies the software that produced the build, so a log shows what to reproduce it with.
	 *
	 * @return array<string, string> Versions, plus the build image's label when `STATICBERG_BUILD_ENVIRONMENT` is set.
	 */
	public function get_environment(): array {
		$plugin      = get_file_data( dirname( __DIR__, 3 ) . '/staticberg.php', array( 'Version' => 'Version' ) );
		$environment = array(
			'staticberg' => $plugin['Version'],
			'wordpress'  => get_bloginfo( 'version' ),
			'php'        => PHP_VERSION,
		);
		// The Docker build environment (milestone 3B) sets this to its own version label.
		$image = getenv( 'STATICBERG_BUILD_ENVIRONMENT' );
		if ( is_string( $image ) && '' !== $image ) {
			$environment['image'] = $image;
		}

		return $environment;
	}
}
