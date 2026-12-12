<?php
/**
 * Builds a static site from committed source in a fresh WordPress, for CI and other unattended runs.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Source\SourceException;
use Staticberg\Source\SourceFilesystem;
use Staticberg\Source\SourceImporter;
use Staticberg\Source\ThemeInstaller;

/**
 * Installs the declared theme, imports the source, runs the shared build, and validates what it wrote.
 *
 * This only sequences existing services. It confirms the theme installation and the removal of WordPress's sample
 * content on the caller's behalf, so a caller must obtain that consent first; the CLI does so with `--yes`. It does
 * not touch a site that already has content, because import refuses one.
 */
final class RepositoryBuilder {
	/**
	 * Builds and validates a static site from a source.
	 *
	 * @param string        $source_path     Source directory, or a ZIP archive of one.
	 * @param string        $destination_url Public URL the site is published at, optionally with a project path prefix.
	 * @param string        $output_dir      New directory for the site; it must not exist.
	 * @param string|null   $request_url     Optional reachable WordPress endpoint for HTTP rendering.
	 * @param \Closure|null $build_runner Optional replacement for the build step, `fn( string $destination_url, string $output_dir, ?string $request_url ): array` returning what {@see BuildService::build()} does. A caller that can start a fresh process passes one, see below.
	 * @return array{environment: array<string, string>, theme: string, imported: array<string, int>, build: array<string, mixed>, findings: list<array{code: string, path: string, target: string}>} Everything the run did and found. A non-empty `findings` means the output must not be published.
	 * @throws RenderException When the destination or output path is unusable, or the build or validation cannot run; installing the theme or importing the source throws {@see SourceException}, which this does not catch.
	 */
	public function build( string $source_path, string $destination_url, string $output_dir, ?string $request_url = null, ?\Closure $build_runner = null ): array {
		$destination = UrlParser::parse( $destination_url );
		if ( ! is_array( $destination ) || ! in_array( $destination['scheme'] ?? '', array( 'http', 'https' ), true ) || empty( $destination['host'] ) ) {
			throw new RenderException( 'invalid_destination_url', 'The destination must be an absolute http or https URL.' );
		}
		// Refuse before installing or importing anything: a run that cannot write its output should leave the site untouched.
		if ( file_exists( $output_dir ) ) {
			throw new RenderException( 'invalid_output_path', 'The build output path must be a new directory.' );
		}

		$theme    = ( new ThemeInstaller() )->install( $source_path, true );
		$imported = ( new SourceImporter() )->import( $source_path, true );
		// Import changes the permalink structure and category base, but this process registered its taxonomies and rewrite
		// state before that, so routes planned here would use the old bases. A runner that builds in a fresh process avoids it.
		$build = null === $build_runner
			? BuildService::get_instance()->build( $destination_url, $output_dir, $request_url )
			: $build_runner( $destination_url, $output_dir, $request_url );

		// Authoring URLs are the site's own origin and the endpoint the renderer fetched from, which may be a container alias.
		$authoring = array();
		foreach ( array( home_url( '/' ), Renderer::get_instance()->get_request_url( $request_url ) ) as $url ) {
			$parts = UrlParser::parse( $url );
			if ( is_array( $parts ) && ! empty( $parts['host'] ) ) {
				$authoring[] = UrlParser::origin( $parts, 'http' );
			}
		}

		return array(
			'environment' => $this->get_environment(),
			'theme'       => $theme['slug'],
			'imported'    => $imported,
			'build'       => $build,
			'findings'    => ( new OutputValidator() )->validate( $output_dir, $destination_url, $authoring ),
		);
	}

	/**
	 * Reads the summary of a finished build back from the manifest it wrote.
	 *
	 * Used when the build ran in another process and only left files behind.
	 *
	 * @param string $output_dir Completed output directory.
	 * @return array{output_directory: string, asset_count: int, route_count: int, routes: list<string>, warnings: list<array{code: string, route: string}>} Same shape as {@see BuildService::build()}.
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
