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
use Staticberg\Build\FreshProcess;
use Staticberg\Build\RepositoryBuilder;
use Staticberg\Build\RenderException;
use Staticberg\Source\PluginInstaller;
use Staticberg\Source\SourceException;
use Staticberg\Source\SourceExporter;
use Staticberg\Source\SourceImporter;
use Staticberg\Source\SourceReader;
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
	 * Exports the site as portable source: published posts, pages, and custom post type items, categories, tags, custom taxonomy terms, referenced media, core settings, design customizations, and the theme and plugin declarations.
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
	 *   - github
	 *   - local
	 * ---
	 *
	 * [--theme-repository=<url>]
	 * : GitHub repository URL, for --theme-source=github.
	 *
	 * [--theme-release=<tag>]
	 * : Tag of the release the installed theme came from, for --theme-source=github.
	 *
	 * [--theme-asset=<name>]
	 * : ZIP file of that release, for --theme-source=github. Needed only when the release has several.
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
		foreach ( array( 'source', 'repository', 'release', 'asset' ) as $field ) {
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
			vsprintf(
				/* translators: 1: posts, 2: pages, 3: custom post type items, 4: categories, 5: tags, 6: custom taxonomy terms, 7: media files, 8: templates, 9: template parts, 10: patterns, 11: navigation menus, 12: Font Library fonts, 13: output path. */
				__( 'Exported %1$d posts, %2$d pages, %3$d custom post type items, %4$d categories, %5$d tags, %6$d custom taxonomy terms, %7$d media files, %8$d templates, %9$d template parts, %10$d patterns, %11$d navigation menus, and %12$d fonts to %13$s.', 'staticberg' ),
				array( ...$this->count_arguments( $summary ), $output )
			)
		);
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
			vsprintf(
				/* translators: 1: posts, 2: pages, 3: custom post type items, 4: categories, 5: tags, 6: custom taxonomy terms, 7: media files, 8: templates, 9: template parts, 10: patterns, 11: navigation menus, 12: Font Library fonts, 13: Markdown documents. */
				__( 'Imported %1$d posts, %2$d pages, %3$d custom post type items, %4$d categories, %5$d tags, %6$d custom taxonomy terms, %7$d media files, %8$d templates, %9$d template parts, %10$d patterns, %11$d navigation menus, %12$d fonts, and %13$d Markdown documents.', 'staticberg' ),
				array( ...$this->count_arguments( $summary ), $summary['documents'] )
			)
		);
	}

	/**
	 * Installs and activates the theme a source declares, or one from a GitHub release.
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
	 * [--release=<tag>]
	 * : Tag of the release to install, such as v1.2.0. Required with --repository. The release needs a ZIP file
	 * of the theme attached to it.
	 *
	 * [--asset=<name>]
	 * : ZIP file of the release. Needed only when it has several and none is named after the repository or slug.
	 *
	 * [--slug=<name>]
	 * : Theme directory to install into. Defaults to the folder inside the ZIP, or the repository name.
	 *
	 * [--replace]
	 * : Update a GitHub theme to another release. Refused if Staticberg did not install it, or its folder holds
	 * a Git checkout or other hidden files.
	 *
	 * [--yes]
	 * : Confirm installing, replacing, and activating the theme.
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=admin staticberg install-theme --source=/tmp/site-source --yes
	 *     wp --user=admin staticberg install-theme --repository=https://github.com/owner/name --release=v1.2.0 --yes
	 *     wp --user=admin staticberg install-theme --repository=https://github.com/owner/name --release=v1.3.0 --replace --yes
	 *
	 * @subcommand install-theme
	 *
	 * @param string[]              $args Positional arguments (unused).
	 * @param array<string, string> $assoc_args Named command arguments.
	 */
	public function install_theme( array $args, array $assoc_args ): void {
		$result = $this->run_install( new ThemeInstaller(), $assoc_args );

		$this->report_install(
			$result,
			array(
				/* translators: %s: theme slug. */
				'installed' => __( 'Installed and activated the theme "%s".', 'staticberg' ),
				/* translators: %s: theme slug. */
				'replaced'  => __( 'Replaced the theme "%s" with the new release; it is active.', 'staticberg' ),
				/* translators: %s: theme slug. */
				'activated' => __( 'Activated the already installed theme "%s".', 'staticberg' ),
				/* translators: %s: theme slug. */
				'unchanged' => __( 'The theme "%s" is already installed and active.', 'staticberg' ),
			)
		);
	}

	/**
	 * Installs and activates the plugins a source declares, or one from a GitHub release.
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
	 * : Public GitHub repository to install from, such as https://github.com/owner/name.
	 *
	 * [--release=<tag>]
	 * : Tag of the release to install, such as v1.2.0. Required with --repository. The release needs a ZIP file
	 * of the plugin attached to it, ready to run.
	 *
	 * [--asset=<name>]
	 * : ZIP file of the release. Needed only when it has several and none is named after the repository or slug.
	 *
	 * [--slug=<name>]
	 * : Plugin directory to install into. Defaults to the folder inside the ZIP, or the repository name.
	 *
	 * [--replace]
	 * : Update a GitHub plugin to another release. Refused if Staticberg did not install it, or its folder holds
	 * a Git checkout or other hidden files.
	 *
	 * [--yes]
	 * : Confirm installing, activating, and replacing plugin code.
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=admin staticberg install-plugin --source=/tmp/site-source --yes
	 *     wp --user=admin staticberg install-plugin --repository=https://github.com/owner/name --release=v1.3.0 --yes
	 *     wp --user=admin staticberg install-plugin --repository=https://github.com/owner/name --release=v1.4.0 --replace --yes
	 *
	 * @subcommand install-plugin
	 *
	 * @param string[]              $args Positional arguments (unused).
	 * @param array<string, string> $assoc_args Named command arguments.
	 */
	public function install_plugin( array $args, array $assoc_args ): void {
		$result = $this->run_install( new PluginInstaller(), $assoc_args );
		if ( array() === $result ) {
			\WP_CLI::success( __( 'The source declares no plugins.', 'staticberg' ) );
			return;
		}

		$messages = array(
			/* translators: %s: plugin slug. */
			'installed' => __( 'Installed and activated the plugin "%s".', 'staticberg' ),
			/* translators: %s: plugin slug. */
			'replaced'  => __( 'Replaced the plugin "%s" with the new release; it is active.', 'staticberg' ),
			/* translators: %s: plugin slug. */
			'activated' => __( 'Activated the already installed plugin "%s".', 'staticberg' ),
			/* translators: %s: plugin slug. */
			'unchanged' => __( 'The plugin "%s" is already installed and active.', 'staticberg' ),
		);
		// A source can declare several plugins; a repository gives one result.
		foreach ( array_is_list( $result ) ? $result : array( $result ) as $plugin ) {
			$this->report_install( $plugin, $messages );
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
		$process = new FreshProcess();
		// Before anything is installed, so a source with no address changes nothing.
		try {
			$destination = ( new SourceReader() )->resolve_destination( $source, $assoc_args['destination'] ?? '' );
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
			$result = $builder->build( $source, $destination, $output, $process->import( ... ), $process->build( ... ), $assoc_args['request-url'] ?? null );
		} catch ( SourceException | RenderException $exception ) {
			$this->log_line( 'error', $exception->getMessage() );
			\WP_CLI::halt( 1 );
			return;
		}

		foreach ( $result['build']['warnings'] as $warning ) {
			$this->log_line( 'warning', BuildDiagnostics::describe_line( $warning['code'], $warning['route'], $warning['target'] ?? '' ) );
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
	 * Reads what an install command was asked to install, and exits on a mix of the two ways to say it.
	 *
	 * @param array<string, string> $assoc_args Named command arguments.
	 * @return array{0: string, 1: string} Source path and repository URL, of which one is empty.
	 */
	private function install_target( array $assoc_args ): array {
		$source = $assoc_args['source'] ?? '';
		// Addresses copied from a browser can end in a slash.
		$repository = rtrim( $assoc_args['repository'] ?? '', '/' );
		if ( ( '' === $source ) === ( '' === $repository ) ) {
			\WP_CLI::error( __( 'Pass either --source or --repository.', 'staticberg' ) );
		}
		if ( '' !== $source && array() !== array_intersect_key( $assoc_args, array_flip( array( 'release', 'asset', 'slug' ) ) ) ) {
			\WP_CLI::error( __( '--release, --asset, and --slug apply only with --repository.', 'staticberg' ) );
		}
		if ( '' !== $repository && ! isset( $assoc_args['release'] ) ) {
			\WP_CLI::error( __( '--repository needs --release.', 'staticberg' ) );
		}

		return array( $source, $repository );
	}

	/**
	 * Runs an install command, and exits with the reason when it is refused.
	 *
	 * @param ThemeInstaller|PluginInstaller $installer  Installer of what the command is about.
	 * @param array<string, string>          $assoc_args Named command arguments.
	 * @return array{slug: string, installed: bool, replaced: bool, activated: bool}|list<array{slug: string, installed: bool, replaced: bool, activated: bool}> What changed; a list for the plugins of a source.
	 */
	private function run_install( ThemeInstaller|PluginInstaller $installer, array $assoc_args ): array {
		list( $source, $repository ) = $this->install_target( $assoc_args );

		$confirmed = isset( $assoc_args['yes'] );
		$replace   = isset( $assoc_args['replace'] );
		try {
			if ( '' === $source ) {
				return $installer->install_repository( $repository, $assoc_args['release'], $assoc_args['asset'] ?? '', $assoc_args['slug'] ?? '', $confirmed, $replace );
			}

			return $installer instanceof ThemeInstaller ? $installer->install( $source, $confirmed, $replace ) : $installer->install_source( $source, $confirmed, $replace );
		} catch ( SourceException $exception ) {
			// Like import, declining exits nonzero instead of prompting; see import_confirming_sample_removal().
			$hint = 'confirmation_required' === $exception->get_error_code() ? ' ' . __( 'Re-run with --yes to continue.', 'staticberg' ) : '';
			if ( 'plugin_conflict' === $exception->get_error_code() && ! $replace ) {
				$hint = ' ' . __( 'Pass --replace to update a GitHub plugin.', 'staticberg' );
			}
			\WP_CLI::error( $exception->getMessage() . $hint );
		}

		// WP_CLI::error() has exited.
		return array();
	}

	/**
	 * Says what installing one theme or plugin changed.
	 *
	 * @param array{slug: string, installed: bool, replaced: bool, activated: bool}            $result   What changed.
	 * @param array{installed: string, replaced: string, activated: string, unchanged: string} $messages Translated message for each outcome, with a placeholder for the slug.
	 */
	private function report_install( array $result, array $messages ): void {
		$outcome = 'unchanged';
		// The most telling change comes first, since installing and replacing activate too.
		foreach ( array( 'installed', 'replaced', 'activated' ) as $change ) {
			if ( $result[ $change ] ) {
				$outcome = $change;
				break;
			}
		}
		\WP_CLI::success( sprintf( $messages[ $outcome ], $result['slug'] ) );
	}

	/**
	 * Orders the counts of an export or import as their messages name them.
	 *
	 * @param array<string, mixed> $summary Summary holding the counts.
	 * @return list<int> Posts, pages, items, categories, tags, terms, media, templates, parts, patterns, menus, and fonts.
	 */
	private function count_arguments( array $summary ): array {
		return array_map(
			static fn( string $kind ): int => $summary[ $kind ],
			array( 'posts', 'pages', 'items', 'categories', 'tags', 'terms', 'media', 'templates', 'parts', 'patterns', 'menus', 'fonts' )
		);
	}

	/**
	 * Reports every validation finding and exits nonzero.
	 *
	 * @param list<array{code: string, path: string, target: string}> $findings Problems found; at least one.
	 * @param string                                                  $output_dir Output directory, which is kept.
	 */
	private function halt_on_findings( array $findings, string $output_dir ): void {
		foreach ( $findings as $finding ) {
			$this->log_line( 'error', BuildDiagnostics::describe_line( $finding['code'], $finding['path'], $finding['target'] ), $finding['path'] );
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
	 * Imports a source, deleting WordPress's sample content only when `--yes` confirms it.
	 *
	 * The first attempt validates everything and changes nothing when confirmation is still needed.
	 * Declining must fail rather than exit successfully, so there is deliberately no interactive
	 * prompt: WP_CLI::confirm() exits with status 0 when the answer is no.
	 *
	 * @param SourceImporter        $importer   Importer to use, which the caller asks afterwards what it replaced.
	 * @param string                $source     Source directory or ZIP.
	 * @param array<string, string> $assoc_args Named command arguments, which carry `--yes`.
	 * @return array{posts: int, pages: int, items: int, categories: int, tags: int, terms: int, media: int, templates: int, parts: int, patterns: int, menus: int, fonts: int, documents: int} Imported counts.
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
