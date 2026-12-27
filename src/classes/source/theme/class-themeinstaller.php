<?php
/**
 * Installs and activates the theme a source declares, or one from a GitHub repository.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * The only place source handling puts code on the site, and only when explicitly confirmed.
 *
 * An installed theme that matches the declaration is only activated, and a different one is refused.
 * The exception is an explicit replace of an untouched GitHub install with another commit. New files
 * are validated in a private staging directory and then renamed into place.
 */
final class ThemeInstaller {
	/**
	 * Installs and activates the declared theme.
	 *
	 * @param string $source_path Source directory, or a ZIP archive of one.
	 * @param bool   $confirmed   Whether the user agreed to install and activate theme code.
	 * @param bool   $replace     Whether an untouched GitHub theme may be replaced with the declared commit.
	 * @return array{slug: string, installed: bool, replaced: bool, activated: bool} What changed.
	 * @throws SourceException With code `confirmation_required`, `theme_conflict`, `theme_install_failed`, `forbidden`, `unsupported_feature`, or a source validation code.
	 */
	public function install( string $source_path, bool $confirmed = false, bool $replace = false ): array {
		return SourceArchive::with_directory(
			$source_path,
			function ( string $directory ) use ( $confirmed, $replace ): array {
				$source = ( new SourceReader() )->read( $directory );
				return $this->install_declared( $source->theme, $source->theme_files, $confirmed, $replace );
			}
		);
	}

	/**
	 * Says what installing a declared theme would have to change, without changing anything.
	 *
	 * Differences in the files of an installed GitHub or local theme are only found by {@see self::install()}.
	 *
	 * @param ThemeDeclaration $declaration Declared theme.
	 * @return array{slug: string, origin: string, change: string} Theme directory, package URL (empty for a local theme), and `install`, `activate`, or `none`.
	 * @throws SourceException With code `forbidden`, or `theme_conflict` for another version of a WordPress.org theme.
	 */
	public function plan( ThemeDeclaration $declaration ): array {
		$this->refresh( $declaration->slug );
		$installed = $this->is_installed( $declaration->slug );
		$change    = 'install';
		if ( $installed ) {
			$change = get_stylesheet() === $declaration->slug ? 'none' : 'activate';
		}
		if ( ( 'none' !== $change && ! current_user_can( 'switch_themes' ) ) || ( 'install' === $change && ! current_user_can( 'install_themes' ) ) ) {
			throw SourceException::create( 'forbidden', __( 'Installing a theme requires an administrator. With WP-CLI, pass --user=<administrator>.', 'staticberg' ) );
		}
		// A release's version is cheap to compare now; other sources need their files, which installing fetches.
		if ( $installed && ThemeDeclaration::WORDPRESS_ORG === $declaration->source ) {
			$this->assert_matches( $declaration, array(), false );
		}

		return array(
			'slug'   => $declaration->slug,
			'origin' => $declaration->package_url(),
			'change' => $change,
		);
	}

	/**
	 * Installs and activates a theme from a GitHub commit, which export then declares.
	 *
	 * @param string $repository   GitHub repository URL.
	 * @param string $commit       Full commit SHA.
	 * @param string $subdirectory Theme directory within the repository, or empty for its root.
	 * @param string $slug         Directory to install into; empty uses the subdirectory or repository name.
	 * @param bool   $confirmed    Whether the user agreed to install and activate theme code.
	 * @param bool   $replace      Whether an untouched GitHub theme in that directory may be replaced.
	 * @param string $ref          Tag the commit was looked up from, recorded beside it.
	 * @return array{slug: string, installed: bool, replaced: bool, activated: bool} What changed.
	 * @throws SourceException With code `invalid_file` for an unusable request, or as for {@see self::install()}.
	 */
	public function install_repository( string $repository, string $commit, string $subdirectory = '', string $slug = '', bool $confirmed = false, bool $replace = false, string $ref = '' ): array {
		if ( '' === $slug ) {
			$slug = '' === $subdirectory ? (string) preg_replace( '/\.git$/', '', basename( $repository ) ) : basename( $subdirectory );
		}
		$declaration = ThemeDeclaration::from_array(
			array(
				'source'       => ThemeDeclaration::GIT,
				'slug'         => $slug,
				'repository'   => $repository,
				'commit'       => $commit,
				'subdirectory' => $subdirectory,
				'ref'          => $ref,
			),
			''
		);

		return $this->install_declared( $declaration, array(), $confirmed, $replace );
	}

	/**
	 * Checks permissions and confirmation, then installs if needed and activates.
	 *
	 * @param ThemeDeclaration      $declaration Declared theme.
	 * @param array<string, string> $local_files Files of a local theme.
	 * @param bool                  $confirmed   Whether the user confirmed.
	 * @param bool                  $replace     Whether replacing was asked for.
	 * @return array{slug: string, installed: bool, replaced: bool, activated: bool} What changed.
	 * @throws SourceException When the theme cannot be installed or activated.
	 */
	private function install_declared( ThemeDeclaration $declaration, array $local_files, bool $confirmed, bool $replace ): array {
		// Only a GitHub commit can be swapped safely; WordPress updates its own directory's themes.
		if ( $replace && ThemeDeclaration::GIT !== $declaration->source ) {
			throw SourceException::create( 'unsupported_feature', __( 'Only a GitHub theme can be replaced.', 'staticberg' ) );
		}
		$this->refresh( $declaration->slug );
		$target    = get_theme_root() . '/' . $declaration->slug;
		$installed = $this->is_installed( $declaration->slug );
		$active    = get_stylesheet() === $declaration->slug;

		if ( ! current_user_can( 'switch_themes' ) || ( ( ! $installed || $replace ) && ! current_user_can( 'install_themes' ) ) ) {
			throw SourceException::create( 'forbidden', __( 'Installing a theme requires an administrator. With WP-CLI, pass --user=<administrator>.', 'staticberg' ) );
		}
		// Changing the site needs consent, given after seeing where the code comes from. Verifying an active theme changes nothing.
		if ( ! $confirmed && ( $replace || ! ( $installed && $active ) ) ) {
			$message = $replace && $installed
				/* translators: 1: theme slug, 2: where the theme comes from. */
				? __( 'This replaces the theme "%1$s" with the code from %2$s and activates it. Theme code runs on this site, so confirm only if you trust it.', 'staticberg' )
				/* translators: 1: theme slug, 2: where the theme comes from. */
				: __( 'This installs and activates the theme "%1$s" from %2$s. Theme code runs on this site, so confirm only if you trust it.', 'staticberg' );
			throw SourceException::create( 'confirmation_required', sprintf( $message, $declaration->slug, $this->origin( $declaration ) ) );
		}

		$replaced = false;
		if ( ! $installed ) {
			$this->place( $declaration, $local_files, $target );
		} elseif ( $replace && $this->can_replace( $declaration->slug, $target ) ) {
			$replaced = $this->replace( $declaration, $target );
			if ( $replaced ) {
				( new SiteTheme() )->mark_replaced( $declaration->slug, $declaration->commit );
			}
		} else {
			$this->assert_matches( $declaration, $local_files, $replace );
		}

		if ( ! $active ) {
			$this->activate( $declaration->slug, $installed ? '' : $target );
		}
		// The installed code is now known to be the declared one, so export can reuse the declaration.
		( new SiteTheme() )->save( $declaration, true );

		return array(
			'slug'      => $declaration->slug,
			'installed' => ! $installed,
			'replaced'  => $replaced,
			'activated' => ! $active,
		);
	}

	/**
	 * Tells whether anything already occupies a theme's directory.
	 *
	 * @param string $slug Theme directory name.
	 * @return bool True also for a broken theme or a symlink, which must not be overwritten.
	 */
	private function is_installed( string $slug ): bool {
		$target = get_theme_root() . '/' . $slug;

		return file_exists( $target ) || is_link( $target ) || wp_get_theme( $slug )->exists();
	}

	/**
	 * Verifies an already installed theme is the declared one.
	 *
	 * A WordPress.org release is identified by its version. A Git commit or local theme has no such
	 * label, so the declared files are compared with the installed ones.
	 *
	 * @param ThemeDeclaration      $declaration Declared theme.
	 * @param array<string, string> $local_files Files of a local theme.
	 * @param bool                  $replace     Whether replacing was asked for but is not safe.
	 * @throws SourceException With code `theme_conflict` when the installed theme differs.
	 */
	private function assert_matches( ThemeDeclaration $declaration, array $local_files, bool $replace ): void {
		$theme = wp_get_theme( $declaration->slug );
		if ( ! $theme->exists() ) {
			$matches = false;
		} elseif ( ThemeDeclaration::WORDPRESS_ORG === $declaration->source ) {
			$matches = (string) $theme->get( 'Version' ) === $declaration->version;
		} else {
			$staging = get_temp_dir() . 'staticberg-theme-' . bin2hex( random_bytes( 8 ) );
			try {
				$this->stage( $declaration, $local_files, $staging );
				$matches = ThemeFiles::hashes( $staging ) === ThemeFiles::hashes( $theme->get_stylesheet_directory() );
			} finally {
				SourceFilesystem::remove_tree( $staging );
			}
		}

		if ( ! $matches ) {
			$message = $replace
				/* translators: %s: theme slug. */
				? __( 'The theme "%s" was not replaced: only a theme that install-theme put in place or checked, with unchanged files and no Git checkout, hidden files, node_modules, or symlink, can be. Remove it yourself and try again.', 'staticberg' )
				/* translators: %s: theme slug. */
				: __( 'A different theme is already installed as "%s". Remove it yourself and try again, or pass --replace to update a GitHub theme.', 'staticberg' );
			throw SourceException::create( 'theme_conflict', sprintf( $message, $declaration->slug ) );
		}
	}

	/**
	 * Tells whether deleting an installed theme's directory would lose nothing.
	 *
	 * @param string $slug   Theme directory name.
	 * @param string $target Its path.
	 * @return bool True for an unchanged GitHub install holding only the files that were compared.
	 */
	private function can_replace( string $slug, string $target ): bool {
		if ( is_link( $target ) || ! is_dir( $target ) ) {
			return false;
		}
		// Comparisons skip hidden files and node_modules, so their presence (a Git checkout, say) is checked separately.
		$skipped = false;
		SourceFilesystem::list_files(
			$target,
			static function ( string $relative ) use ( &$skipped ): bool {
				$included = ThemeFiles::is_included( $relative );
				$skipped  = $skipped || ! $included;

				return $included;
			}
		);

		return ! $skipped && ( new SiteTheme() )->is_untouched_git_theme( $slug );
	}

	/**
	 * Swaps an installed theme's files for the declared ones, restoring them if the new ones cannot run.
	 *
	 * @param ThemeDeclaration $declaration Git declaration.
	 * @param string           $target      Installed theme directory.
	 * @return bool False when the installed files already are the declared ones.
	 * @throws SourceException When the new theme is unusable or cannot be moved into place.
	 */
	private function replace( ThemeDeclaration $declaration, string $target ): bool {
		$suffix  = bin2hex( random_bytes( 8 ) );
		$staging = dirname( $target ) . '/.staticberg-theme-' . $suffix;
		$backup  = $staging . '-previous';
		try {
			$this->stage( $declaration, array(), $staging );
			if ( ThemeFiles::hashes( $staging ) === ThemeFiles::hashes( $target ) ) {
				return false;
			}

			SourceFilesystem::rename( $target, $backup );
			$swapped = false;
			try {
				SourceFilesystem::rename( $staging, $target );
				$this->refresh( $declaration->slug );
				$this->assert_runnable( $declaration->slug );
				$swapped = true;
			} finally {
				if ( ! $swapped ) {
					SourceFilesystem::remove_tree( $target );
					SourceFilesystem::rename( $backup, $target );
					$this->refresh( $declaration->slug );
				}
			}
			SourceFilesystem::remove_tree( $backup );
		} finally {
			SourceFilesystem::remove_tree( $staging );
		}

		return true;
	}

	/**
	 * Puts a new theme into the themes directory.
	 *
	 * @param ThemeDeclaration      $declaration Declared theme.
	 * @param array<string, string> $local_files Files of a local theme.
	 * @param string                $target      Theme directory, which does not exist.
	 * @throws SourceException When the theme is unusable or cannot be written.
	 */
	private function place( ThemeDeclaration $declaration, array $local_files, string $target ): void {
		// Staged beside the target so the final move is a rename; WordPress ignores hidden theme directories.
		$staging = dirname( $target ) . '/.staticberg-theme-' . bin2hex( random_bytes( 8 ) );
		try {
			$this->stage( $declaration, $local_files, $staging );
			SourceFilesystem::rename( $staging, $target );
		} finally {
			SourceFilesystem::remove_tree( $staging );
		}
		$this->refresh( $declaration->slug );
	}

	/**
	 * Collects the declared theme's files into a new directory and validates them.
	 *
	 * @param ThemeDeclaration      $declaration Declared theme.
	 * @param array<string, string> $local_files Files of a local theme.
	 * @param string                $staging     New directory; the caller removes it.
	 * @throws SourceException When downloading, extracting, or validating fails.
	 */
	private function stage( ThemeDeclaration $declaration, array $local_files, string $staging ): void {
		if ( ThemeDeclaration::LOCAL === $declaration->source ) {
			foreach ( $local_files as $relative => $absolute ) {
				SourceFilesystem::copy_file( $absolute, $staging . '/' . $relative );
			}
		} else {
			$this->download( $declaration, $staging );
		}

		ThemeFiles::assert_block_theme( ThemeFiles::list( $staging ), $this->origin( $declaration ) );
		if ( ThemeDeclaration::WORDPRESS_ORG === $declaration->source ) {
			$version = ThemeFiles::header( SourceFilesystem::read_file( $staging . '/style.css' ), 'Version' );
			if ( $version !== $declaration->version ) {
				throw SourceException::create(
					'theme_install_failed',
					sprintf(
						/* translators: 1: declared version, 2: version found. */
						__( 'The downloaded theme is version "%2$s", not the declared "%1$s".', 'staticberg' ),
						$declaration->version,
						$version
					),
					$this->origin( $declaration )
				);
			}
		}
	}

	/**
	 * Downloads a package and extracts the theme from it.
	 *
	 * @param ThemeDeclaration $declaration WordPress.org or Git declaration.
	 * @param string           $staging     New directory for the theme files.
	 * @throws SourceException With code `theme_install_failed` when the download fails, or an archive code.
	 */
	private function download( ThemeDeclaration $declaration, string $staging ): void {
		require_once ABSPATH . 'wp-admin/includes/file.php';

		$url     = $declaration->package_url();
		$package = download_url( $url );
		if ( is_wp_error( $package ) ) {
			throw SourceException::create(
				'theme_install_failed',
				sprintf(
					/* translators: %s: error message. */
					__( 'The theme package could not be downloaded: %s', 'staticberg' ),
					$package->get_error_message()
				),
				$url
			);
		}

		// Both package kinds wrap everything in one directory; a Git theme may sit deeper inside it.
		$prefix = '' === $declaration->subdirectory ? '' : $declaration->subdirectory . '/';
		try {
			SourceArchive::extract(
				$package,
				$staging,
				static function ( string $name ) use ( $prefix ): ?string {
					$relative = (string) substr( $name, (int) strpos( $name, '/' ) + 1 );
					if ( ! str_contains( $name, '/' ) || ! str_starts_with( $relative, $prefix ) ) {
						return null;
					}
					$relative = substr( $relative, strlen( $prefix ) );

					// Skipped entries are never validated, so unrelated repository files cannot block an install.
					return ThemeFiles::is_included( $relative ) ? $relative : null;
				}
			);
		} finally {
			wp_delete_file( $package );
		}
	}

	/**
	 * Activates an installed theme, removing it again if it was just installed and cannot run here.
	 *
	 * @param string $slug     Theme directory name.
	 * @param string $new_path Directory this run created, or an empty string for a theme that was already installed.
	 * @throws SourceException With code `theme_install_failed`.
	 */
	private function activate( string $slug, string $new_path ): void {
		try {
			$this->assert_runnable( $slug );
		} catch ( SourceException $exception ) {
			if ( '' !== $new_path ) {
				SourceFilesystem::remove_tree( $new_path );
				$this->refresh( $slug );
			}
			throw $exception;
		}

		switch_theme( $slug );
		if ( get_stylesheet() !== $slug ) {
			throw SourceException::create( 'theme_install_failed', __( 'WordPress did not activate the theme.', 'staticberg' ), $slug );
		}
	}

	/**
	 * Requires an installed theme to be usable on this site.
	 *
	 * Neither is checked by switch_theme(), so a broken theme would blank the site.
	 *
	 * @param string $slug Theme directory name.
	 * @throws SourceException With code `theme_install_failed`.
	 */
	private function assert_runnable( string $slug ): void {
		$theme = wp_get_theme( $slug );
		$error = $theme->exists() ? validate_theme_requirements( $slug ) : $theme->errors();
		if ( is_wp_error( $error ) ) {
			throw SourceException::create( 'theme_install_failed', wp_strip_all_tags( $error->get_error_message() ), $slug );
		}
	}

	/**
	 * Makes WordPress look at the themes directory again for one theme.
	 *
	 * `wp_clean_themes_cache()` alone only clears themes that are in the cached directory scan, so a theme
	 * that appeared or disappeared during this process would keep its old state.
	 *
	 * @param string $slug Theme directory name.
	 */
	private function refresh( string $slug ): void {
		search_theme_directories( true );
		wp_get_theme( $slug )->cache_delete();
	}

	/**
	 * Describes where a theme comes from, for messages.
	 *
	 * @param ThemeDeclaration $declaration Declared theme.
	 * @return string Package URL, or the source directory of a local theme.
	 */
	private function origin( ThemeDeclaration $declaration ): string {
		return ThemeDeclaration::LOCAL === $declaration->source ? 'themes/' . $declaration->slug : $declaration->package_url();
	}
}
