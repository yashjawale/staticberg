<?php
/**
 * Provides the WP-CLI static build, source export, theme and plugin install, and source import commands.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Build\BuildDiagnostics;
use Staticberg\Build\BuildService;
use Staticberg\Build\BuildStore;
use Staticberg\Build\RepositoryBuilder;
use Staticberg\Build\RenderException;
use Staticberg\Source\GitHubTags;
use Staticberg\Source\PluginInstaller;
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
			\WP_CLI::add_command( 'staticberg install-plugin', array( $this, 'install_plugin' ) );
			\WP_CLI::add_command( 'staticberg ci-build', array( $this, 'ci_build' ) );
		}
	}

	/**
	 * Builds the static site into a new directory and checks it for broken links and missing files.
	 *
	 * Exits nonzero when the check finds a problem. The output is then kept for inspection and must not be published.
	 *
	 * ## OPTIONS
	 *
	 * --output=<directory>
	 * : New output directory. It must not already exist.
	 *
	 * [--destination=<url>]
	 * : Public URL the site is published at, optionally with a project path prefix. Defaults to the address saved in Staticberg's settings, which an import takes from the source's .staticberg/site.json.
	 *
	 * [--request-url=<url>]
	 * : Optional reachable WordPress endpoint for HTTP rendering.
	 *
	 * [--skip-validation]
	 * : Do not check the output. ci-build uses this because it validates the output itself.
	 *
	 * ## EXAMPLES
	 *
	 *     wp staticberg build --destination=https://example.org/project/ --output=/tmp/staticberg-site
	 *
	 * @param string[]              $args Positional arguments (unused).
	 * @param array<string, string> $assoc_args Named command arguments.
	 */
	public function build( array $args, array $assoc_args ): void {
		// A site that was imported or built before has its address saved, so a build needs no flag; a flag overrides it.
		$destination_url = '' !== ( $assoc_args['destination'] ?? '' ) ? $assoc_args['destination'] : BuildStore::get_instance()->destination_url();
		$output_dir      = $assoc_args['output'] ?? '';
		$request_url     = $assoc_args['request-url'] ?? null;
		if ( '' === $output_dir ) {
			\WP_CLI::error( __( '--output is required.', 'staticberg' ) );
		}
		if ( '' === $destination_url ) {
			\WP_CLI::error( __( 'No address is saved for this site. Pass --destination, or save the website address in Staticberg\'s settings.', 'staticberg' ) );
		}

		try {
			$result   = BuildService::get_instance()->build( $destination_url, $output_dir, $request_url );
			$findings = isset( $assoc_args['skip-validation'] ) ? array() : BuildService::get_instance()->validate( $output_dir, $destination_url, $request_url );
		} catch ( RenderException $exception ) {
			\WP_CLI::error( $exception->getMessage() );
			return;
		}
		if ( array() !== $findings ) {
			$this->halt_on_findings( $findings, $output_dir );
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
	 * Exports the site as portable source: published posts and pages, categories, tags, referenced media, core settings, design customizations, and the theme and plugin declarations.
	 *
	 * Active plugins that cannot be pinned are left out with a warning. Drafts, private, scheduled, and password-protected content are never exported. Export fails
	 * for site features source cannot preserve yet instead of silently dropping them.
	 *
	 * ## OPTIONS
	 *
	 * --output=<path>
	 * : New directory, or a new path ending in .zip. It must not already exist.
	 *
	 * [--destination=<url>]
	 * : Public URL the site is published at, recorded in the source as "destination". Defaults to the address saved in Staticberg's settings; export fails when there is neither.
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
	 *     wp staticberg export --output=/tmp/site-source --destination=https://owner.github.io/project/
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
			$summary = ( new SourceExporter() )->export( $output, array() === $theme ? null : $theme, $assoc_args['destination'] ?? '' );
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
	 * This is the only command, besides ci-build, that adds theme code to the site. An installed theme is replaced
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
	 * : Full commit SHA. --repository needs this or --ref.
	 *
	 * [--ref=<tag>]
	 * : Tag to install, such as v1.2.0, instead of --commit. Its commit is looked up on GitHub and recorded with
	 * it, and the dashboard then offers updates to higher version tags.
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
	 *     wp --user=admin staticberg install-theme --repository=https://github.com/owner/name --ref=v1.3.0 --replace --yes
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
		if ( '' !== $source && array() !== array_intersect_key( $assoc_args, array_flip( array( 'commit', 'ref', 'subdirectory', 'slug' ) ) ) ) {
			\WP_CLI::error( __( '--commit, --ref, --subdirectory, and --slug apply only with --repository.', 'staticberg' ) );
		}
		if ( isset( $assoc_args['commit'], $assoc_args['ref'] ) ) {
			\WP_CLI::error( __( 'Pass either --commit or --ref.', 'staticberg' ) );
		}

		try {
			$installer = new ThemeInstaller();
			$confirmed = isset( $assoc_args['yes'] );
			$replace   = isset( $assoc_args['replace'] );
			$commit    = $assoc_args['commit'] ?? '';
			$ref       = $assoc_args['ref'] ?? '';
			if ( isset( $assoc_args['ref'] ) ) {
				$commit = ( new GitHubTags() )->resolve( $repository, $ref );
				/* translators: 1: tag name, 2: commit SHA. */
				\WP_CLI::log( sprintf( __( 'Tag %1$s is commit %2$s.', 'staticberg' ), $ref, $commit ) );
			}
			$result = '' !== $source
				? $installer->install( $source, $confirmed, $replace )
				: $installer->install_repository( $repository, $commit, $assoc_args['subdirectory'] ?? '', $assoc_args['slug'] ?? '', $confirmed, $replace, $ref );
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
	 * Installs and activates the plugins a source declares, or one from a GitHub repository.
	 *
	 * An installed plugin that differs is replaced only with --replace. Run it as an administrator. Pass either
	 * --source or --repository; later exports declare the installed plugins.
	 *
	 * ## OPTIONS
	 *
	 * [--source=<path>]
	 * : Source directory or ZIP file whose declared plugins to install.
	 *
	 * [--repository=<url>]
	 * : Public GitHub repository to install from, such as https://github.com/owner/name. It must hold the plugin
	 * as it runs, because nothing is built after downloading it.
	 *
	 * [--commit=<sha>]
	 * : Full commit SHA. --repository needs this or --ref.
	 *
	 * [--ref=<tag>]
	 * : Tag to install, such as v1.2.0, instead of --commit. Its commit is looked up on GitHub and recorded with it.
	 *
	 * [--subdirectory=<path>]
	 * : Plugin directory inside the repository.
	 *
	 * [--slug=<name>]
	 * : Plugin directory to install into. Defaults to the subdirectory or repository name.
	 *
	 * [--replace]
	 * : Update a GitHub plugin to another commit. Refused if its files were changed since it was installed.
	 *
	 * [--yes]
	 * : Confirm installing, activating, and replacing plugin code.
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=admin staticberg install-plugin --source=/tmp/site-source --yes
	 *     wp --user=admin staticberg install-plugin --repository=https://github.com/owner/name --ref=v1.3.0 --yes
	 *     wp --user=admin staticberg install-plugin --repository=https://github.com/owner/name --ref=v1.4.0 --replace --yes
	 *
	 * @subcommand install-plugin
	 *
	 * @param string[]              $args Positional arguments (unused).
	 * @param array<string, string> $assoc_args Named command arguments.
	 */
	public function install_plugin( array $args, array $assoc_args ): void {
		$source = $assoc_args['source'] ?? '';
		// Addresses copied from a browser can end in a slash.
		$repository = rtrim( $assoc_args['repository'] ?? '', '/' );
		if ( ( '' === $source ) === ( '' === $repository ) ) {
			\WP_CLI::error( __( 'Pass either --source or --repository.', 'staticberg' ) );
		}
		if ( '' !== $source && array() !== array_intersect_key( $assoc_args, array_flip( array( 'commit', 'ref', 'subdirectory', 'slug' ) ) ) ) {
			\WP_CLI::error( __( '--commit, --ref, --subdirectory, and --slug apply only with --repository.', 'staticberg' ) );
		}
		if ( isset( $assoc_args['commit'], $assoc_args['ref'] ) ) {
			\WP_CLI::error( __( 'Pass either --commit or --ref.', 'staticberg' ) );
		}

		try {
			$installer = new PluginInstaller();
			$confirmed = isset( $assoc_args['yes'] );
			$replace   = isset( $assoc_args['replace'] );
			$commit    = $assoc_args['commit'] ?? '';
			$ref       = $assoc_args['ref'] ?? '';
			if ( isset( $assoc_args['ref'] ) ) {
				$commit = ( new GitHubTags() )->resolve( $repository, $ref );
				/* translators: 1: tag name, 2: commit SHA. */
				\WP_CLI::log( sprintf( __( 'Tag %1$s is commit %2$s.', 'staticberg' ), $ref, $commit ) );
			}
			$results = '' !== $source
				? $installer->install_source( $source, $confirmed, $replace )
				: array( $installer->install_repository( $repository, $commit, $assoc_args['subdirectory'] ?? '', $assoc_args['slug'] ?? '', $confirmed, $ref, $replace ) );
		} catch ( SourceException $exception ) {
			// Like import, declining exits nonzero instead of prompting; see import_confirming_sample_removal().
			$hint = 'confirmation_required' === $exception->get_error_code() ? ' ' . __( 'Re-run with --yes to continue.', 'staticberg' ) : '';
			if ( 'plugin_conflict' === $exception->get_error_code() && ! isset( $assoc_args['replace'] ) ) {
				$hint = ' ' . __( 'Pass --replace to update a GitHub plugin.', 'staticberg' );
			}
			\WP_CLI::error( $exception->getMessage() . $hint );
			return;
		}

		if ( array() === $results ) {
			\WP_CLI::success( __( 'The source declares no plugins.', 'staticberg' ) );
			return;
		}
		foreach ( $results as $result ) {
			if ( $result['installed'] ) {
				/* translators: %s: plugin slug. */
				$message = __( 'Installed and activated the plugin "%s".', 'staticberg' );
			} elseif ( $result['replaced'] ) {
				/* translators: %s: plugin slug. */
				$message = __( 'Replaced the plugin "%s" with the new commit; it is active.', 'staticberg' );
			} elseif ( $result['activated'] ) {
				/* translators: %s: plugin slug. */
				$message = __( 'Activated the already installed plugin "%s".', 'staticberg' );
			} else {
				/* translators: %s: plugin slug. */
				$message = __( 'The plugin "%s" is already installed and active.', 'staticberg' );
			}
			\WP_CLI::success( sprintf( $message, $result['slug'] ) );
		}
	}

	/**
	 * Builds and validates a static site from source in a fresh WordPress, for CI.
	 *
	 * Installs and activates the theme and plugins the source declares, imports the source, builds the site,
	 * and checks the output for broken links and assets, a missing 404 page, and leftover authoring URLs.
	 * It needs a new WordPress site, because import refuses one that already has content.
	 * Run it as an administrator. It exits nonzero when anything fails, and then the output must not
	 * be published; a build that fails validation keeps its output directory for inspection.
	 *
	 * ## OPTIONS
	 *
	 * --source=<path>
	 * : Source directory or ZIP file.
	 *
	 * --output=<directory>
	 * : New output directory. It must not already exist.
	 *
	 * [--destination=<url>]
	 * : Public URL the site is published at, with the project path for a GitHub project site. Defaults to the "destination" in the source's .staticberg/site.json; a value given here overrides it.
	 *
	 * [--request-url=<url>]
	 * : Optional reachable WordPress endpoint for HTTP rendering.
	 *
	 * [--yes]
	 * : Required. Confirms that theme and plugin code from the source's declarations is installed and activated, and that WordPress's sample content is deleted.
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=admin staticberg ci-build --source=/source --output=/output --yes
	 *     wp --user=admin staticberg ci-build --source=/source --destination=https://preview.example.org/ --output=/output --yes
	 *
	 * @subcommand ci-build
	 *
	 * @param string[]              $args Positional arguments (unused).
	 * @param array<string, string> $assoc_args Named command arguments.
	 */
	public function ci_build( array $args, array $assoc_args ): void {
		$source = $assoc_args['source'] ?? '';
		$output = $assoc_args['output'] ?? '';
		if ( '' === $source || '' === $output ) {
			\WP_CLI::error( __( '--source and --output are required.', 'staticberg' ) );
		}
		if ( ! isset( $assoc_args['yes'] ) ) {
			// Like import, declining exits nonzero instead of prompting, so an unattended job cannot proceed unconfirmed.
			\WP_CLI::error( __( 'This installs the theme and plugins the source declares, deletes WordPress\'s sample content, and builds the site. Their code runs on this site, so confirm only if you trust the source. Re-run with --yes to continue.', 'staticberg' ) );
		}

		$builder = new RepositoryBuilder();
		// Before anything is installed, so a source with no address changes nothing.
		try {
			$destination = $builder->resolve_destination( $source, $assoc_args['destination'] ?? '' );
		} catch ( SourceException $exception ) {
			$this->log_line( 'error', $exception->getMessage() );
			\WP_CLI::halt( 1 );
			return;
		}
		$environment = $builder->get_environment();
		$this->log_line(
			'notice',
			sprintf(
				/* translators: %s: software versions. */
				__( 'Build environment: %s.', 'staticberg' ),
				implode( ', ', array_map( static fn( string $name, string $version ): string => $name . ' ' . $version, array_keys( $environment ), $environment ) )
			)
		);

		try {
			$result = $builder->build( $source, $destination, $output, $this->get_fresh_process_import_runner(), $this->get_fresh_process_build_runner( $builder ), $assoc_args['request-url'] ?? null );
		} catch ( SourceException | RenderException $exception ) {
			$this->log_line( 'error', $exception->getMessage() );
			\WP_CLI::halt( 1 );
			return;
		}

		foreach ( $result['build']['warnings'] as $warning ) {
			$this->log_line( 'warning', BuildDiagnostics::describe_warning( $warning ) );
		}
		if ( array() !== $result['findings'] ) {
			$this->halt_on_findings( $result['findings'], $output );
			return;
		}

		\WP_CLI::success(
			sprintf(
				/* translators: 1: number of routes, 2: number of assets, 3: output directory. */
				__( 'Built and validated %1$d routes and %2$d assets in %3$s.', 'staticberg' ),
				$result['build']['route_count'],
				$result['build']['asset_count'],
				$output
			)
		);
	}

	/**
	 * Creates an import step that runs `wp staticberg import` in a new process.
	 *
	 * The theme was just installed and activated in this process, which still holds WordPress's earlier cached
	 * "theme not found" for it; importing here would reject the theme's page templates. A new process starts from the
	 * stored state, like any later request.
	 *
	 * @return \Closure `fn( string $source_path ): void` that throws {@see SourceException} when the import fails.
	 */
	private function get_fresh_process_import_runner(): \Closure {
		return function ( string $source_path ): void {
			$process = $this->run_in_new_process( 'staticberg import --yes --source=' . escapeshellarg( $source_path ) );
			if ( 0 !== $process->return_code ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text CLI diagnostic from the import command's error stream; never rendered as HTML.
				throw SourceException::create( 'import_failed', $this->describe_process_error( $process ) );
			}
		};
	}

	/**
	 * Creates a build step that runs `wp staticberg build` in a new process.
	 *
	 * Import changes the permalink structure and the category and tag bases. The importing process had already
	 * registered its taxonomies, so a build in it would plan archive routes with the old bases and miss the ones
	 * the site's own links use. A new process starts from the stored state, like any later request.
	 *
	 * @param RepositoryBuilder $builder Reads the finished build's summary back from its manifest.
	 * @return \Closure `fn( string $destination_url, string $output_dir, ?string $request_url ): array` that returns the build summary.
	 */
	private function get_fresh_process_build_runner( RepositoryBuilder $builder ): \Closure {
		return function ( string $destination_url, string $output_dir, ?string $request_url ) use ( $builder ): array {
			// ci-build validates the finished output itself, so that it can report every finding.
			$command = 'staticberg build --skip-validation --destination=' . escapeshellarg( $destination_url ) . ' --output=' . escapeshellarg( $output_dir );
			if ( null !== $request_url ) {
				$command .= ' --request-url=' . escapeshellarg( $request_url );
			}
			$process = $this->run_in_new_process( $command );
			if ( 0 !== $process->return_code ) {
				// The build command already removed its partial output and printed why on its error stream.
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text CLI diagnostic from the build command's error stream; never rendered as HTML.
				throw new RenderException( 'build_failed', $this->describe_process_error( $process ) );
			}

			return $builder->read_build_summary( $output_dir );
		};
	}

	/**
	 * Runs a WP-CLI command in a new PHP process and captures its result without exiting.
	 *
	 * @param string $command Command line without the leading `wp`.
	 * @return object{return_code: int, stdout: string, stderr: string} The finished process.
	 */
	private function run_in_new_process( string $command ): object {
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
	private function describe_process_error( object $process ): string {
		return (string) preg_replace( '/^Error:\s*/', '', trim( $process->stderr ) );
	}

	/**
	 * Reports every validation finding and exits nonzero.
	 *
	 * @param list<array{code: string, path: string, target: string}> $findings Problems found; at least one.
	 * @param string                                                  $output_dir Output directory, which is kept.
	 */
	private function halt_on_findings( array $findings, string $output_dir ): void {
		foreach ( $findings as $finding ) {
			$this->log_line( 'error', BuildDiagnostics::describe_finding( $finding ), $finding['path'] );
		}
		$this->log_line(
			'error',
			sprintf(
				/* translators: 1: number of problems, 2: output directory. */
				_n( 'The build has %1$d problem and must not be published. The output was kept at %2$s for inspection.', 'The build has %1$d problems and must not be published. The output was kept at %2$s for inspection.', count( $findings ), 'staticberg' ),
				count( $findings ),
				$output_dir
			)
		);
		\WP_CLI::halt( 1 );
	}

	/**
	 * Writes one diagnostic line, as a GitHub Actions annotation when running there.
	 *
	 * @param string $level   `notice`, `warning`, or `error`.
	 * @param string $message Message text.
	 * @param string $file    Optional output file the message is about.
	 */
	private function log_line( string $level, string $message, string $file = '' ): void {
		if ( 'true' === getenv( 'GITHUB_ACTIONS' ) ) {
			\WP_CLI::line( BuildDiagnostics::annotation( $level, $message, $file ) );
			return;
		}
		if ( 'error' === $level ) {
			// Printed rather than raised so every problem is listed; the caller exits nonzero afterwards.
			\WP_CLI::line( 'Error: ' . $message );
		} elseif ( 'warning' === $level ) {
			\WP_CLI::warning( $message );
		} else {
			\WP_CLI::log( $message );
		}
	}

	/**
	 * Imports portable source into an empty site.
	 *
	 * The theme and plugins declared by the source must already be active; see `wp staticberg install-theme` and
	 * `wp staticberg install-plugin`.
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
			$importer = new SourceImporter();
			$summary  = $this->import_confirming_sample_removal( $importer, $source, $assoc_args );
			$replaced = $importer->replaced_destination();
		} catch ( SourceException $exception ) {
			\WP_CLI::error( $exception->getMessage() );
			return;
		}

		if ( '' !== $replaced ) {
			\WP_CLI::warning(
				sprintf(
					/* translators: 1: the website address saved before the import, 2: the address the source records, which is saved now. */
					__( 'The saved website address %1$s was replaced by the one the source records, %2$s.', 'staticberg' ),
					$replaced,
					BuildStore::get_instance()->destination_url()
				)
			);
		}
		\WP_CLI::success(
			sprintf(
				/* translators: 1: posts, 2: pages, 3: categories, 4: tags, 5: media files, 6: templates, 7: template parts, 8: patterns, 9: navigation menus, 10: Font Library fonts, 11: Markdown documents. */
				__( 'Imported %1$d posts, %2$d pages, %3$d categories, %4$d tags, %5$d media files, %6$d templates, %7$d template parts, %8$d patterns, %9$d navigation menus, %10$d fonts, and %11$d Markdown documents.', 'staticberg' ),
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
				$summary['documents']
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
	 * @param SourceImporter        $importer   Importer to use, which the caller asks afterwards what it replaced.
	 * @param string                $source     Source directory or ZIP.
	 * @param array<string, string> $assoc_args Named command arguments, which carry `--yes`.
	 * @return array{posts: int, pages: int, categories: int, tags: int, media: int, templates: int, parts: int, patterns: int, menus: int, fonts: int, documents: int} Imported counts.
	 * @throws SourceException When the import fails.
	 */
	private function import_confirming_sample_removal( SourceImporter $importer, string $source, array $assoc_args ): array {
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
