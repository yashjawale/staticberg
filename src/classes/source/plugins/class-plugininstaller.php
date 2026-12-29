<?php
/**
 * Installs and activates the plugins a source declares, or one from a GitHub repository.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Puts plugin code on the site, and only when explicitly confirmed.
 *
 * An installed plugin that matches its declaration is only activated, and a different one is refused. The
 * exception is an explicit replace of an untouched GitHub install with another commit. New files are
 * validated in a private staging directory and then renamed into place.
 */
final class PluginInstaller {
	/**
	 * Installs and activates the plugins a source declares.
	 *
	 * @param string $source_path Source directory, or a ZIP archive of one.
	 * @param bool   $confirmed   Whether the user agreed to install and activate plugin code.
	 * @param bool   $replace     Whether untouched GitHub plugins may be replaced with the declared commits.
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
	 * Installs and activates one plugin from a GitHub commit, which export then declares.
	 *
	 * @param string $repository   GitHub repository URL.
	 * @param string $commit       Full commit SHA.
	 * @param string $subdirectory Plugin directory within the repository, or empty for its root.
	 * @param string $slug         Directory to install into; empty uses the subdirectory or repository name.
	 * @param bool   $confirmed    Whether the user agreed to install and activate plugin code.
	 * @param string $ref          Tag the commit was looked up from, recorded beside it.
	 * @param bool   $replace      Whether an untouched GitHub plugin in that directory may be replaced.
	 * @return array{slug: string, installed: bool, replaced: bool, activated: bool} What changed.
	 * @throws SourceException With code `invalid_file` for an unusable request, or as for {@see self::install()}.
	 */
	public function install_repository( string $repository, string $commit, string $subdirectory = '', string $slug = '', bool $confirmed = false, string $ref = '', bool $replace = false ): array {
		if ( '' === $slug ) {
			$slug = '' === $subdirectory ? (string) preg_replace( '/\.git$/', '', basename( $repository ) ) : basename( $subdirectory );
		}
		$declaration = PluginDeclaration::from_array(
			array(
				'source'       => PluginDeclaration::GIT,
				'slug'         => $slug,
				'repository'   => $repository,
				'commit'       => $commit,
				'subdirectory' => $subdirectory,
				'ref'          => $ref,
			),
			''
		);

		return $this->install( array( $declaration ), $confirmed, $replace )[0];
	}

	/**
	 * Says what installing declared plugins would have to change, without changing anything.
	 *
	 * Differences in the files of an installed GitHub plugin are only found by {@see self::install()}.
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
			// A release's version is cheap to compare now; a commit needs its files, which installing fetches.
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
	 * @param bool                $replace   Whether untouched GitHub plugins may be replaced.
	 * @return list<array{slug: string, installed: bool, replaced: bool, activated: bool}> What changed, in the order given.
	 * @throws SourceException With code `confirmation_required`, `plugin_conflict`, `plugin_install_failed`, `forbidden`, or a source validation code.
	 */
	public function install( array $plugins, bool $confirmed = false, bool $replace = false ): array {
		$plugins = array_values( $plugins );
		$plan    = $this->plan( $plugins );
		$changes = array();
		foreach ( $plan as $index => $step ) {
			if ( 'none' !== $step['change'] || ( $replace && PluginDeclaration::GIT === $plugins[ $index ]->source ) ) {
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
					$this->place( $declaration );
					$created[] = $declaration->slug;
				} elseif ( PluginDeclaration::GIT === $declaration->source ) {
					if ( $replace && $this->can_replace( $declaration->slug ) ) {
						$replaced[ $index ] = $this->replace( $declaration );
						// Recorded at once: the new files stay even if a later plugin fails.
						$site->save( $declaration );
					} else {
						$this->assert_matches( $declaration, $replace );
					}
				}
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
					}
				}
				wp_clean_plugins_cache( false );
			}
		}

		$results = array();
		foreach ( $plugins as $index => $declaration ) {
			// The installed code is now known to be the declared one, so export can declare it.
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
	 * Puts a new plugin into the plugins directory.
	 *
	 * @param PluginDeclaration $declaration Declared plugin, whose directory does not exist.
	 * @throws SourceException When the plugin is unusable or cannot be written.
	 */
	private function place( PluginDeclaration $declaration ): void {
		// Staged beside the target so the final move is a rename; WordPress ignores hidden plugin directories.
		$staging = WP_PLUGIN_DIR . '/.staticberg-plugin-' . bin2hex( random_bytes( 8 ) );
		try {
			$this->stage( $declaration, $staging );
			SourceFilesystem::rename( $staging, WP_PLUGIN_DIR . '/' . $declaration->slug );
		} finally {
			SourceFilesystem::remove_tree( $staging );
		}
		wp_clean_plugins_cache( false );
	}

	/**
	 * Tells whether deleting an installed plugin's directory would lose nothing.
	 *
	 * @param string $slug Plugin directory name.
	 * @return bool True for an unchanged GitHub install holding only the files that were compared.
	 */
	private function can_replace( string $slug ): bool {
		$target = WP_PLUGIN_DIR . '/' . $slug;

		// Comparisons skip hidden files and node_modules, so their presence (a Git checkout, say) is checked separately.
		return ! is_link( $target ) && ( new SitePlugins() )->is_untouched_git_plugin( $slug ) && ThemeFiles::holds_only_included( $target );
	}

	/**
	 * Swaps an installed plugin's files for the declared ones, restoring them if WordPress cannot run the new ones.
	 *
	 * The new code is not loaded here, because the old version already is, and loading both would be fatal.
	 *
	 * @param PluginDeclaration $declaration Git declaration.
	 * @return bool False when the installed files already are the declared ones.
	 * @throws SourceException When the new plugin is unusable or cannot be moved into place.
	 */
	private function replace( PluginDeclaration $declaration ): bool {
		require_once ABSPATH . 'wp-admin/includes/file.php';

		$site    = new SitePlugins();
		$file    = $site->main_file( $declaration->slug );
		$target  = WP_PLUGIN_DIR . '/' . $declaration->slug;
		$staging = WP_PLUGIN_DIR . '/.staticberg-plugin-' . bin2hex( random_bytes( 8 ) );
		$backup  = $staging . '-previous';
		try {
			$this->stage( $declaration, $staging );
			if ( ThemeFiles::hashes( $staging ) === ThemeFiles::hashes( $target ) ) {
				return false;
			}

			SourceFilesystem::rename( $target, $backup );
			$swapped = false;
			try {
				SourceFilesystem::rename( $staging, $target );
				wp_clean_plugins_cache( false );
				// WordPress keeps the main file's path in its list of active plugins, so a renamed one would go inactive.
				if ( $site->main_file( $declaration->slug ) !== $file ) {
					throw SourceException::create( 'plugin_install_failed', __( 'The new version has another main file. Delete the plugin and install it again.', 'staticberg' ), $declaration->slug );
				}
				$requirements = validate_plugin_requirements( $file );
				if ( is_wp_error( $requirements ) ) {
					throw SourceException::create( 'plugin_install_failed', trim( wp_strip_all_tags( $requirements->get_error_message() ) ), $declaration->slug );
				}
				$swapped = true;
			} finally {
				if ( ! $swapped ) {
					SourceFilesystem::remove_tree( $target );
					SourceFilesystem::rename( $backup, $target );
					wp_clean_plugins_cache( false );
				}
				// PHP may still hold the replaced files in compiled form.
				foreach ( ThemeFiles::list( $target ) as $path ) {
					wp_opcache_invalidate( $path, true );
				}
			}
			SourceFilesystem::remove_tree( $backup );
		} finally {
			SourceFilesystem::remove_tree( $staging );
		}

		return true;
	}

	/**
	 * Verifies an installed directory holds exactly the declared commit.
	 *
	 * @param PluginDeclaration $declaration Git declaration.
	 * @param bool              $replace     Whether replacing was asked for but is not safe.
	 * @throws SourceException With code `plugin_conflict` when the files differ.
	 */
	private function assert_matches( PluginDeclaration $declaration, bool $replace ): void {
		$staging = get_temp_dir() . 'staticberg-plugin-' . bin2hex( random_bytes( 8 ) );
		try {
			$this->stage( $declaration, $staging );
			if ( ThemeFiles::hashes( $staging ) !== ThemeFiles::hashes( WP_PLUGIN_DIR . '/' . $declaration->slug ) ) {
				throw $replace
					? SourceException::create(
						'plugin_conflict',
						sprintf(
							/* translators: %s: plugin slug. */
							__( 'The plugin "%s" was not replaced: only a GitHub plugin that Staticberg installed, with unchanged files and no Git checkout, hidden files, node_modules, or symlink, can be. Delete it under Plugins and try again.', 'staticberg' ),
							$declaration->slug
						)
					)
					: $this->conflict( $declaration );
			}
		} finally {
			SourceFilesystem::remove_tree( $staging );
		}
	}

	/**
	 * Downloads the declared plugin into a new directory and checks it is one.
	 *
	 * @param PluginDeclaration $declaration Declared plugin.
	 * @param string            $staging     New directory; the caller removes it.
	 * @throws SourceException With code `plugin_install_failed`, or an archive code.
	 */
	private function stage( PluginDeclaration $declaration, string $staging ): void {
		SourcePackage::extract( $declaration->package_url(), $declaration->subdirectory, $staging, 'plugin_install_failed' );

		$versions = array();
		foreach ( ThemeFiles::list( $staging ) as $relative => $absolute ) {
			if ( ! str_contains( $relative, '/' ) && str_ends_with( $relative, '.php' ) ) {
				$contents = SourceFilesystem::read_file( $absolute );
				if ( '' !== ThemeFiles::header( $contents, 'Plugin Name' ) ) {
					$versions[] = ThemeFiles::header( $contents, 'Version' );
				}
			}
		}
		if ( array() === $versions ) {
			throw SourceException::create( 'plugin_install_failed', __( 'This is not a plugin: no PHP file at its top level has a "Plugin Name" header. A plugin in a folder of its repository needs that folder named.', 'staticberg' ), $declaration->package_url() );
		}
		if ( PluginDeclaration::WORDPRESS_ORG === $declaration->source && ! in_array( $declaration->version, $versions, true ) ) {
			throw SourceException::create(
				'plugin_install_failed',
				sprintf(
					/* translators: 1: declared version, 2: version found. */
					__( 'The downloaded plugin is version "%2$s", not the declared "%1$s".', 'staticberg' ),
					$declaration->version,
					$versions[0]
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
