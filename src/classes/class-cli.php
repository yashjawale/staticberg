<?php
/**
 * Provides the WP-CLI static build, source export, and source import commands.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Source\SourceException;
use Staticberg\Source\SourceExporter;
use Staticberg\Source\SourceImporter;
use Staticberg\Traits\Singleton;

/**
 * Adapts WP-CLI arguments to the shared build and source services.
 */
final class CLI {
	use Singleton;

	/**
	 * Registers the commands when WP-CLI is available.
	 */
	public function init(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'staticberg build', array( $this, 'build' ) );
			\WP_CLI::add_command( 'staticberg export', array( $this, 'export' ) );
			\WP_CLI::add_command( 'staticberg import', array( $this, 'import' ) );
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

	/**
	 * Exports the site as portable source: published posts and pages, categories, tags, referenced media, and core settings.
	 *
	 * Drafts, private, scheduled, and password-protected content are never exported. Export fails
	 * for site features source cannot preserve yet instead of silently dropping them.
	 *
	 * ## OPTIONS
	 *
	 * --output=<path>
	 * : New directory, or a new path ending in .zip. It must not already exist.
	 *
	 * ## EXAMPLES
	 *
	 *     wp staticberg export --output=/tmp/site-source
	 *     wp staticberg export --output=/tmp/site-source.zip
	 *
	 * @param string[]              $args Positional arguments (unused).
	 * @param array<string, string> $assoc_args Named command arguments.
	 */
	public function export( array $args, array $assoc_args ): void {
		$output = $assoc_args['output'] ?? '';
		if ( '' === $output ) {
			\WP_CLI::error( __( '--output is required.', 'staticberg' ) );
		}

		try {
			$summary = ( new SourceExporter() )->export( $output );
		} catch ( SourceException $exception ) {
			\WP_CLI::error( $exception->getMessage() );
			return;
		}

		foreach ( $summary['warnings'] as $warning ) {
			\WP_CLI::warning( $warning );
		}
		\WP_CLI::success(
			sprintf(
				/* translators: 1: posts, 2: pages, 3: categories, 4: tags, 5: media files, 6: output path. */
				__( 'Exported %1$d posts, %2$d pages, %3$d categories, %4$d tags, and %5$d media files to %6$s.', 'staticberg' ),
				$summary['posts'],
				$summary['pages'],
				$summary['categories'],
				$summary['tags'],
				$summary['media'],
				$output
			)
		);
	}

	/**
	 * Imports portable source into an empty site.
	 *
	 * The site must contain nothing beyond WordPress's untouched sample content, which is deleted
	 * after confirmation. Run it as an administrator, for example with --user=admin. If an import
	 * fails midway there is no rollback: reset the site and import again.
	 *
	 * ## OPTIONS
	 *
	 * --source=<path>
	 * : Source directory or ZIP file.
	 *
	 * [--yes]
	 * : Confirm deleting WordPress's untouched sample content, which import requires on a new site.
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=admin staticberg import --source=/tmp/site-source --yes
	 *
	 * @param string[]              $args Positional arguments (unused).
	 * @param array<string, string> $assoc_args Named command arguments.
	 */
	public function import( array $args, array $assoc_args ): void {
		$source = $assoc_args['source'] ?? '';
		if ( '' === $source ) {
			\WP_CLI::error( __( '--source is required.', 'staticberg' ) );
		}

		try {
			$summary = $this->import_confirming_sample_removal( $source, $assoc_args );
		} catch ( SourceException $exception ) {
			\WP_CLI::error( $exception->getMessage() );
			return;
		}

		\WP_CLI::success(
			sprintf(
				/* translators: 1: posts, 2: pages, 3: categories, 4: tags, 5: media files. */
				__( 'Imported %1$d posts, %2$d pages, %3$d categories, %4$d tags, and %5$d media files.', 'staticberg' ),
				$summary['posts'],
				$summary['pages'],
				$summary['categories'],
				$summary['tags'],
				$summary['media']
			)
		);
	}

	/**
	 * Imports a source, deleting WordPress's sample content only when `--yes` confirms it.
	 *
	 * The first attempt validates everything and changes nothing when confirmation is still needed.
	 * Declining must fail rather than exit successfully, so there is deliberately no interactive
	 * prompt: WP_CLI::confirm() exits with status 0 when the answer is no.
	 *
	 * @param string                $source     Source directory or ZIP.
	 * @param array<string, string> $assoc_args Named command arguments, which carry `--yes`.
	 * @return array{posts: int, pages: int, categories: int, tags: int, media: int} Imported counts.
	 * @throws SourceException When the import fails.
	 */
	private function import_confirming_sample_removal( string $source, array $assoc_args ): array {
		$importer = new SourceImporter();
		try {
			return $importer->import( $source );
		} catch ( SourceException $exception ) {
			if ( 'sample_content_present' !== $exception->get_error_code() ) {
				throw $exception;
			}
			if ( ! isset( $assoc_args['yes'] ) ) {
				// WP_CLI::error() exits with a nonzero status, so declining never looks like success.
				\WP_CLI::error( $exception->getMessage() . ' ' . __( 'Re-run with --yes to delete it and continue.', 'staticberg' ) );
			}
		}

		return $importer->import( $source, true );
	}
}
