<?php
/**
 * Provides the WP-CLI static build, source export, theme install, and source import commands.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Build\BuildService;
use Staticberg\Build\RenderException;
use Staticberg\Source\SourceException;
use Staticberg\Source\SourceExporter;
use Staticberg\Source\SourceImporter;
use Staticberg\Source\ThemeInstaller;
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
			\WP_CLI::add_command( 'staticberg install-theme', array( $this, 'install_theme' ) );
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
	 * Exports the site as portable source: published posts and pages, categories, tags, referenced media, core settings, design customizations, and the theme declaration.
	 *
	 * Drafts, private, scheduled, and password-protected content are never exported. Export fails
	 * for site features source cannot preserve yet instead of silently dropping them.
	 *
	 * ## OPTIONS
	 *
	 * --output=<path>
	 * : New directory, or a new path ending in .zip. It must not already exist.
	 *
	 * [--theme-source=<source>]
	 * : Where the active theme comes from. Defaults to what an import, theme install, or export recorded for the active theme, otherwise wordpress.org.
	 * ---
	 * options:
	 *   - wordpress.org
	 *   - git
	 *   - local
	 * ---
	 *
	 * [--theme-repository=<url>]
	 * : GitHub repository URL, for --theme-source=git.
	 *
	 * [--theme-commit=<sha>]
	 * : Full commit SHA of the installed theme, for --theme-source=git.
	 *
	 * [--theme-subdirectory=<path>]
	 * : Theme directory inside the repository, for --theme-source=git.
	 *
	 * ## EXAMPLES
	 *
	 *     wp staticberg export --output=/tmp/site-source
	 *     wp staticberg export --output=/tmp/site-source.zip --theme-source=local
	 *
	 * @param string[]              $args Positional arguments (unused).
	 * @param array<string, string> $assoc_args Named command arguments.
	 */
	public function export( array $args, array $assoc_args ): void {
		$output = $assoc_args['output'] ?? '';
		if ( '' === $output ) {
			\WP_CLI::error( __( '--output is required.', 'staticberg' ) );
		}

		$theme = array();
		foreach ( array( 'source', 'repository', 'commit', 'subdirectory' ) as $field ) {
			if ( isset( $assoc_args[ 'theme-' . $field ] ) ) {
				$theme[ $field ] = $assoc_args[ 'theme-' . $field ];
			}
		}

		try {
			$summary = ( new SourceExporter() )->export( $output, array() === $theme ? null : $theme );
		} catch ( SourceException $exception ) {
			\WP_CLI::error( $exception->getMessage() );
			return;
		}

		foreach ( $summary['warnings'] as $warning ) {
			\WP_CLI::warning( $warning );
		}
		\WP_CLI::success(
			sprintf(
				/* translators: 1: posts, 2: pages, 3: categories, 4: tags, 5: media files, 6: templates, 7: template parts, 8: patterns, 9: navigation menus, 10: Font Library fonts, 11: output path. */
				__( 'Exported %1$d posts, %2$d pages, %3$d categories, %4$d tags, %5$d media files, %6$d templates, %7$d template parts, %8$d patterns, %9$d navigation menus, and %10$d fonts to %11$s.', 'staticberg' ),
				$summary['posts'],
				$summary['pages'],
				$summary['categories'],
				$summary['tags'],
				$summary['media'],
				$summary['templates'],
				$summary['parts'],
				$summary['patterns'],
				$summary['menus'],
				$summary['fonts'],
				$output
			)
		);
	}

	/**
	 * Installs and activates the theme a source declares, or one from a GitHub repository.
	 *
	 * This is the only command that adds theme code to the site. An installed theme is replaced
	 * only with --replace. Run it as an administrator. Pass either --source or --repository; later exports
	 * declare the installed theme.
	 *
	 * ## OPTIONS
	 *
	 * [--source=<path>]
	 * : Source directory or ZIP file whose declared theme to install.
	 *
	 * [--repository=<url>]
	 * : Public GitHub repository to install from, such as https://github.com/owner/name.
	 *
	 * [--commit=<sha>]
	 * : Full commit SHA, required with --repository.
	 *
	 * [--subdirectory=<path>]
	 * : Theme directory inside the repository.
	 *
	 * [--slug=<name>]
	 * : Theme directory to install into. Defaults to the subdirectory or repository name.
	 *
	 * [--replace]
	 * : Update a GitHub theme to another commit. Refused if its files were changed since it was installed.
	 *
	 * [--yes]
	 * : Confirm installing, replacing, and activating the theme.
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=admin staticberg install-theme --source=/tmp/site-source --yes
	 *     wp --user=admin staticberg install-theme --repository=https://github.com/owner/name --commit=<sha> --yes
	 *     wp --user=admin staticberg install-theme --repository=https://github.com/owner/name --commit=<new-sha> --replace --yes
	 *
	 * @subcommand install-theme
	 *
	 * @param string[]              $args Positional arguments (unused).
	 * @param array<string, string> $assoc_args Named command arguments.
	 */
	public function install_theme( array $args, array $assoc_args ): void {
		$source     = $assoc_args['source'] ?? '';
		$repository = $assoc_args['repository'] ?? '';
		if ( ( '' === $source ) === ( '' === $repository ) ) {
			\WP_CLI::error( __( 'Pass either --source or --repository.', 'staticberg' ) );
		}
		if ( '' !== $source && array() !== array_intersect_key( $assoc_args, array_flip( array( 'commit', 'subdirectory', 'slug' ) ) ) ) {
			\WP_CLI::error( __( '--commit, --subdirectory, and --slug apply only with --repository.', 'staticberg' ) );
		}

		try {
			$installer = new ThemeInstaller();
			$confirmed = isset( $assoc_args['yes'] );
			$replace   = isset( $assoc_args['replace'] );
			$result    = '' !== $source
				? $installer->install( $source, $confirmed, $replace )
				: $installer->install_repository( $repository, $assoc_args['commit'] ?? '', $assoc_args['subdirectory'] ?? '', $assoc_args['slug'] ?? '', $confirmed, $replace );
		} catch ( SourceException $exception ) {
			// Like import, declining exits nonzero instead of prompting; see import_confirming_sample_removal().
			$hint = 'confirmation_required' === $exception->get_error_code() ? ' ' . __( 'Re-run with --yes to continue.', 'staticberg' ) : '';
			\WP_CLI::error( $exception->getMessage() . $hint );
			return;
		}

		if ( $result['installed'] ) {
			/* translators: %s: theme slug. */
			$message = __( 'Installed and activated the theme "%s".', 'staticberg' );
		} elseif ( $result['replaced'] ) {
			/* translators: %s: theme slug. */
			$message = __( 'Replaced the theme "%s" with the new commit; it is active.', 'staticberg' );
		} elseif ( $result['activated'] ) {
			/* translators: %s: theme slug. */
			$message = __( 'Activated the already installed theme "%s".', 'staticberg' );
		} else {
			/* translators: %s: theme slug. */
			$message = __( 'The theme "%s" is already installed and active.', 'staticberg' );
		}
		\WP_CLI::success( sprintf( $message, $result['slug'] ) );
	}

	/**
	 * Imports portable source into an empty site.
	 *
	 * The theme declared by the source must already be active; see `wp staticberg install-theme`.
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
				/* translators: 1: posts, 2: pages, 3: categories, 4: tags, 5: media files, 6: templates, 7: template parts, 8: patterns, 9: navigation menus, 10: Font Library fonts. */
				__( 'Imported %1$d posts, %2$d pages, %3$d categories, %4$d tags, %5$d media files, %6$d templates, %7$d template parts, %8$d patterns, %9$d navigation menus, and %10$d fonts.', 'staticberg' ),
				$summary['posts'],
				$summary['pages'],
				$summary['categories'],
				$summary['tags'],
				$summary['media'],
				$summary['templates'],
				$summary['parts'],
				$summary['patterns'],
				$summary['menus'],
				$summary['fonts']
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
	 * @return array{posts: int, pages: int, categories: int, tags: int, media: int, templates: int, parts: int, patterns: int, menus: int, fonts: int} Imported counts.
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
