<?php
/**
 * Installs and activates the plugins a source declares, or one from a GitHub release.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Puts plugin code on the site, and only when explicitly confirmed.
 *
 * An installed plugin that matches its declaration is only activated, and a different one is refused. The
 * exception is an explicit replace of a GitHub plugin Staticberg installed with another release. WordPress's
 * own installer unpacks and places the files.
 */
final class PluginInstaller {
	/**
	 * Installs and activates the plugins a source declares.
	 *
	 * @param string $source_path Source directory, or a ZIP archive of one.
	 * @param bool   $confirmed   Whether the user agreed to install and activate plugin code.
	 * @param bool   $replace     Whether GitHub plugins Staticberg installed may be replaced with the declared releases.
	 * @return list<array{slug: string, installed: bool, replaced: bool, activated: bool}> What changed.
	 * @throws SourceException As for {@see self::install()}, or a source validation code.
	 */
	public function install_source( string $source_path, bool $confirmed = false, bool $replace = false ): array {
		return SourceArchive::with_directory(
			$source_path,
			fn( string $directory ): array => $this->install( ( new SourceReader() )->read( $directory )->plugins, $confirmed, $replace )
		);
	}

	/**
	 * Installs and activates one plugin from a GitHub release, which export then declares.
	 *
	 * @param string $repository GitHub repository URL.
	 * @param string $release    Tag of the release.
	 * @param string $asset      ZIP file of the release; empty when there is only one, or one named after the repository or slug.
	 * @param string $slug       Directory to install into; empty uses the ZIP's folder or the repository name.
	 * @param bool   $confirmed  Whether the user agreed to install and activate plugin code.
	 * @param bool   $replace    Whether a GitHub plugin Staticberg installed in that directory may be replaced.
	 * @return array{slug: string, installed: bool, replaced: bool, activated: bool} What changed.
	 * @throws SourceException As for {@see GitHubReleases::pin()} or {@see self::install()}.
	 */
	public function install_repository( string $repository, string $release, string $asset = '', string $slug = '', bool $confirmed = false, bool $replace = false ): array {
		$pin         = ( new GitHubReleases() )->pin( $repository, $release, $asset, $slug, 'plugin_install_failed' );
		$declaration = PluginDeclaration::from_array(
			array(
				'source'     => PluginDeclaration::GITHUB,
				'slug'       => $pin['slug'],
				'repository' => $repository,
				'release'    => $release,
				'asset'      => $pin['asset'],
				'sha256'     => $pin['sha256'],
			),
			''
		);

		return $this->install( array( $declaration ), $confirmed, $replace )[0];
	}

	/**
	 * Says what installing declared plugins would have to change, without changing anything.
	 *
	 * Another release of an installed GitHub plugin is only refused by {@see self::install()}.
	 *
	 * @param PluginDeclaration[] $plugins Declared plugins.
	 * @return list<array{slug: string, origin: string, change: string}> Directory, package URL, and `install`, `activate`, or `none` for each.
	 * @throws SourceException With code `forbidden`, or `plugin_conflict` for another version of a WordPress.org plugin.
	 */
	public function plan( array $plugins ): array {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		$site = new SitePlugins();
		$plan = array();
		wp_clean_plugins_cache( false );
		foreach ( $plugins as $declaration ) {
			$installed = $this->is_installed( $declaration->slug );
			$file      = $site->main_file( $declaration->slug );
			$change    = 'install';
			if ( $installed ) {
				$change = '' !== $file && is_plugin_active( $file ) ? 'none' : 'activate';
			}
			if ( ( 'none' !== $change && ! current_user_can( 'activate_plugins' ) ) || ( 'install' === $change && ! current_user_can( 'install_plugins' ) ) ) {
				throw SourceException::create( 'forbidden', __( 'Installing a plugin requires an administrator. With WP-CLI, pass --user=<administrator>.', 'staticberg' ) );
			}
			// Only a version conflict is refused here, since a GitHub plugin may be replaced.
			if ( $installed && ( '' === $file || ( PluginDeclaration::WORDPRESS_ORG === $declaration->source && $site->version( $file ) !== $declaration->version ) ) ) {
				throw $this->conflict( $declaration );
			}
			$plan[] = array(
				'slug'   => $declaration->slug,
				'origin' => $declaration->package_url(),
				'change' => $change,
			);
		}

		return $plan;
	}

	/**
	 * Installs what is missing and activates the declared plugins, replacing GitHub ones when asked to.
	 *
	 * @param PluginDeclaration[] $plugins   Declared plugins.
	 * @param bool                $confirmed Whether the user confirmed.
	 * @param bool                $replace   Whether GitHub plugins Staticberg installed may be replaced.
	 * @return list<array{slug: string, installed: bool, replaced: bool, activated: bool}> What changed, in the order given.
	 * @throws SourceException With code `confirmation_required`, `plugin_conflict`, `plugin_install_failed`, `forbidden`, or a source validation code.
	 */
	public function install( array $plugins, bool $confirmed = false, bool $replace = false ): array {
		$plugins = array_values( $plugins );
		$plan    = $this->plan( $plugins );
		$changes = array();
		foreach ( $plan as $index => $step ) {
			if ( 'none' !== $step['change'] || ( $replace && PluginDeclaration::GITHUB === $plugins[ $index ]->source ) ) {
				$changes[] = sprintf( '"%s" (%s)', $step['slug'], $step['origin'] );
			}
		}
		// Changing the site needs consent, given after seeing where the code comes from. Verifying active plugins changes nothing.
		if ( ! $confirmed && array() !== $changes ) {
			$message = $replace
				/* translators: %s: list of plugins and where each comes from. */
				? __( 'This installs, activates, or replaces these plugins: %s. Plugin code runs on this site, so confirm only if you trust it.', 'staticberg' )
				/* translators: %s: list of plugins and where each comes from. */
				: __( 'This installs and activates these plugins: %s. Plugin code runs on this site, so confirm only if you trust it.', 'staticberg' );
			throw SourceException::create( 'confirmation_required', sprintf( $message, implode( ', ', $changes ) ) );
		}

		$site     = new SitePlugins();
		$created  = array();
		$replaced = array();
		$done     = false;
		try {
			foreach ( $plugins as $index => $declaration ) {
				if ( 'install' === $plan[ $index ]['change'] ) {
					$this->install_package( $declaration, fn( string $directory ) => $this->check( $declaration, $directory ), false );
					$created[] = $declaration->slug;
				} elseif ( PluginDeclaration::GITHUB === $declaration->source && ! $site->holds( $declaration ) ) {
					if ( ! $replace || ! $this->can_replace( $declaration->slug ) ) {
						throw $replace ? $this->not_replaceable( $declaration ) : $this->conflict( $declaration );
					}
					$this->replace( $declaration );
					$replaced[ $index ] = true;
				} else {
					continue;
				}
				// Recorded at once: the files stay even if a later plugin fails, and a retry must know them.
				$site->save( $declaration );
			}
			$this->activate( array_column( $plan, 'slug' ) );
			$done = true;
		} finally {
			// A plugin this run added and could not activate is removed again, so a retry starts clean.
			if ( ! $done ) {
				foreach ( $created as $slug ) {
					$file = $site->main_file( $slug );
					if ( '' === $file || ! is_plugin_active( $file ) ) {
						SourceFilesystem::remove_tree( WP_PLUGIN_DIR . '/' . $slug );
						$site->forget( $slug . '/' . $slug . '.php', true );
					}
				}
				wp_clean_plugins_cache( false );
			}
		}

		$results = array();
		foreach ( $plugins as $index => $declaration ) {
			// Also plugins that were already there, so export can declare them.
			$site->save( $declaration );
			$results[] = array(
				'slug'      => $declaration->slug,
				'installed' => 'install' === $plan[ $index ]['change'],
				'replaced'  => $replaced[ $index ] ?? false,
				'activated' => 'none' !== $plan[ $index ]['change'],
			);
		}

		return $results;
	}

	/**
	 * Tells whether anything already occupies a plugin's directory.
	 *
	 * @param string $slug Plugin directory name.
	 * @return bool True also for a broken plugin or a symlink, which must not be overwritten.
	 */
	private function is_installed( string $slug ): bool {
		$target = WP_PLUGIN_DIR . '/' . $slug;

		return file_exists( $target ) || is_link( $target );
	}

	/**
	 * Downloads a plugin's ZIP and has WordPress install it, leaving the old files when it is refused.
	 *
	 * @param PluginDeclaration $declaration Declared plugin.
	 * @param \Closure          $check       `fn( string $directory ): void` that sees the unpacked files and throws to refuse them.
	 * @param bool              $overwrite   Whether to replace the installed plugin.
	 * @throws SourceException When the plugin is unusable or cannot be written.
	 */
	private function install_package( PluginDeclaration $declaration, \Closure $check, bool $overwrite ): void {
		$package = SourcePackage::download( $declaration->package_url(), 'plugin_install_failed', $declaration->sha256 );
		try {
			SourcePackage::install( 'plugin', $package, $declaration->slug, $check, $overwrite, 'plugin_install_failed' );
		} finally {
			wp_delete_file( $package );
			wp_clean_plugins_cache( false );
		}
	}

	/**
	 * Tells whether an installed plugin may be replaced.
	 *
	 * @param string $slug Plugin directory name.
	 * @return bool True for a GitHub install without hidden files, `node_modules`, or symlinks, such as a Git checkout.
	 */
	private function can_replace( string $slug ): bool {
		$target = WP_PLUGIN_DIR . '/' . $slug;

		return ! is_link( $target ) && ( new SitePlugins() )->is_from_github( $slug ) && ThemeFiles::holds_only_included( $target );
	}

	/**
	 * Swaps an installed plugin's files for the declared ones, keeping them if WordPress cannot run the new ones.
	 *
	 * The new code is not loaded here, because the old version already is, and loading both would be fatal.
	 *
	 * @param PluginDeclaration $declaration GitHub declaration.
	 * @throws SourceException When the new plugin is unusable or cannot be written.
	 */
	private function replace( PluginDeclaration $declaration ): void {
		$file  = ( new SitePlugins() )->main_file( $declaration->slug );
		$check = function ( string $directory ) use ( $declaration, $file ): void {
			$this->check( $declaration, $directory );
			// WordPress keeps the main file's path in its list of active plugins, so a renamed one would go inactive.
			$main = $directory . '/' . basename( $file );
			if ( ! is_file( $main ) || '' === ThemeFiles::header( SourceFilesystem::read_file( $main ), 'Plugin Name' ) ) {
				throw SourceException::create( 'plugin_install_failed', __( 'The new version has another main file. Delete the plugin and install it again.', 'staticberg' ), $declaration->slug );
			}
		};
		$this->install_package( $declaration, $check, true );
	}

	/**
	 * Words the refusal to replace an installed plugin.
	 *
	 * @param PluginDeclaration $declaration GitHub declaration.
	 * @return SourceException Failure with code `plugin_conflict`.
	 */
	private function not_replaceable( PluginDeclaration $declaration ): SourceException {
		return SourceException::create(
			'plugin_conflict',
			sprintf(
				/* translators: %s: plugin slug. */
				__( 'The plugin "%s" was not replaced: only a plugin that Staticberg installed from GitHub, with no Git checkout, hidden files, node_modules, or symlink, can be. Delete it under Plugins and try again.', 'staticberg' ),
				$declaration->slug
			)
		);
	}

	/**
	 * Requires unpacked WordPress.org files to be the declared version.
	 *
	 * WordPress's installer has already required a plugin header and compatible PHP and WordPress versions.
	 *
	 * @param PluginDeclaration $declaration Declared plugin.
	 * @param string            $directory   Unpacked plugin.
	 * @throws SourceException With code `plugin_install_failed`.
	 */
	private function check( PluginDeclaration $declaration, string $directory ): void {
		if ( PluginDeclaration::WORDPRESS_ORG !== $declaration->source ) {
			return;
		}
		$versions = array();
		foreach ( ThemeFiles::list( $directory ) as $relative => $absolute ) {
			if ( ! str_contains( $relative, '/' ) && str_ends_with( $relative, '.php' ) ) {
				$contents = SourceFilesystem::read_file( $absolute );
				if ( '' !== ThemeFiles::header( $contents, 'Plugin Name' ) ) {
					$versions[] = ThemeFiles::header( $contents, 'Version' );
				}
			}
		}
		if ( ! in_array( $declaration->version, $versions, true ) ) {
			throw SourceException::create(
				'plugin_install_failed',
				sprintf(
					/* translators: 1: declared version, 2: version found. */
					__( 'The downloaded plugin is version "%2$s", not the declared "%1$s".', 'staticberg' ),
					$declaration->version,
					$versions[0] ?? ''
				),
				$declaration->package_url()
			);
		}
	}

	/**
	 * Activates the declared plugins, however they depend on each other.
	 *
	 * @param string[] $slugs Installed plugin directories.
	 * @throws SourceException With code `plugin_install_failed`.
	 */
	private function activate( array $slugs ): void {
		$site    = new SitePlugins();
		$pending = array();
		foreach ( $slugs as $slug ) {
			$file = $site->main_file( $slug );
			if ( ! is_plugin_active( $file ) ) {
				$pending[ $slug ] = $file;
			}
		}

		// WordPress refuses a plugin whose required plugins are not active yet, so keep going while any pass helps.
		while ( array() !== $pending ) {
			$failure = null;
			$before  = count( $pending );
			foreach ( $pending as $slug => $file ) {
				$error = $this->activate_one( $file );
				if ( is_plugin_active( $file ) ) {
					unset( $pending[ $slug ] );
				} else {
					$failure ??= array( $slug, $error );
				}
			}
			if ( count( $pending ) === $before ) {
				throw SourceException::create( 'plugin_install_failed', $failure[1], $failure[0] );
			}
		}
	}

	/**
	 * Activates one plugin.
	 *
	 * @param string $file Path below the plugins directory.
	 * @return string Why it failed, or an empty string. Unexpected output is reported although WordPress activates the plugin.
	 */
	private function activate_one( string $file ): string {
		$buffers = ob_get_level();
		try {
			$result = activate_plugin( $file );
		} catch ( \Throwable $failure ) {
			// Loading the file failed; close the buffer activate_plugin() had opened.
			while ( ob_get_level() > $buffers ) {
				ob_end_clean();
			}

			return $failure->getMessage();
		}

		return is_wp_error( $result ) ? trim( wp_strip_all_tags( $result->get_error_message() ) ) : '';
	}

	/**
	 * Words the refusal to overwrite an installed plugin.
	 *
	 * @param PluginDeclaration $declaration Declared plugin.
	 * @return SourceException Failure with code `plugin_conflict`.
	 */
	private function conflict( PluginDeclaration $declaration ): SourceException {
		return SourceException::create(
			'plugin_conflict',
			sprintf(
				/* translators: %s: plugin slug. */
				__( 'A different plugin, or another version of it, is already installed as "%s". Delete it under Plugins and try again.', 'staticberg' ),
				$declaration->slug
			)
		);
	}
}
