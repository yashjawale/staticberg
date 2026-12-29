<?php
/**
 * Installs and activates the theme a source declares, or one from a GitHub release.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * The only place source handling puts code on the site, and only when explicitly confirmed.
 *
 * An installed theme that matches the declaration is only activated, and a different one is refused.
 * The exception is an explicit replace of an untouched GitHub install with another release. WordPress's
 * own installer unpacks and places a downloaded theme; a local theme's files are copied.
 */
final class ThemeInstaller {
	/**
	 * Installs and activates the declared theme.
	 *
	 * @param string $source_path Source directory, or a ZIP archive of one.
	 * @param bool   $confirmed   Whether the user agreed to install and activate theme code.
	 * @param bool   $replace     Whether an untouched GitHub theme may be replaced with the declared release.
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
	 * Installs and activates a theme from a GitHub release, which export then declares.
	 *
	 * @param string $repository GitHub repository URL.
	 * @param string $release    Tag of the release.
	 * @param string $asset      ZIP file of the release; empty when there is only one, or one named after the repository or slug.
	 * @param string $slug       Directory to install into; empty uses the ZIP's folder or the repository name.
	 * @param bool   $confirmed  Whether the user agreed to install and activate theme code.
	 * @param bool   $replace    Whether an untouched GitHub theme in that directory may be replaced.
	 * @return array{slug: string, installed: bool, replaced: bool, activated: bool} What changed.
	 * @throws SourceException As for {@see GitHubReleases::pin()} or {@see self::install()}.
	 */
	public function install_repository( string $repository, string $release, string $asset = '', string $slug = '', bool $confirmed = false, bool $replace = false ): array {
		$pin         = ( new GitHubReleases() )->pin( $repository, $release, $asset, $slug, 'theme_install_failed' );
		$declaration = ThemeDeclaration::from_array(
			array(
				'source'     => ThemeDeclaration::GITHUB,
				'slug'       => $pin['slug'],
				'repository' => $repository,
				'release'    => $release,
				'asset'      => $pin['asset'],
				'sha256'     => $pin['sha256'],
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
		// Only a GitHub release can be swapped safely; WordPress updates its own directory's themes.
		if ( $replace && ThemeDeclaration::GITHUB !== $declaration->source ) {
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
				( new SiteTheme() )->mark_replaced( $declaration->slug, $declaration->sha256 );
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
	 * A WordPress.org release is identified by its version. A GitHub release or local theme is not,
	 * so the declared files are compared with the installed ones.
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
			$temporary = get_temp_dir() . 'staticberg-theme-' . bin2hex( random_bytes( 8 ) );
			$package   = '';
			try {
				if ( ThemeDeclaration::LOCAL === $declaration->source ) {
					$this->copy( $local_files, $temporary );
					$expected = $temporary;
				} else {
					$package  = SourcePackage::download( $declaration->package_url(), 'theme_install_failed', $declaration->sha256 );
					$expected = SourcePackage::unpack( $package, $temporary );
				}
				$matches = ThemeFiles::hashes( $expected ) === ThemeFiles::hashes( $theme->get_stylesheet_directory() );
			} finally {
				SourceFilesystem::remove_tree( $temporary );
				if ( '' !== $package ) {
					wp_delete_file( $package );
				}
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
		return ThemeFiles::holds_only_included( $target ) && ( new SiteTheme() )->is_untouched_github_theme( $slug );
	}

	/**
	 * Swaps an installed theme's files for the declared ones, keeping them if WordPress cannot run the new ones.
	 *
	 * @param ThemeDeclaration $declaration GitHub declaration.
	 * @param string           $target      Installed theme directory.
	 * @return bool False when the installed files already are the declared ones.
	 * @throws SourceException When the new theme is unusable or cannot be written.
	 */
	private function replace( ThemeDeclaration $declaration, string $target ): bool {
		$package   = SourcePackage::download( $declaration->package_url(), 'theme_install_failed', $declaration->sha256 );
		$temporary = get_temp_dir() . 'staticberg-theme-' . bin2hex( random_bytes( 8 ) );
		try {
			if ( ThemeFiles::hashes( SourcePackage::unpack( $package, $temporary ) ) === ThemeFiles::hashes( $target ) ) {
				return false;
			}
			SourcePackage::install( 'theme', $package, $declaration->slug, fn( string $directory ) => $this->check( $declaration, $directory ), true, 'theme_install_failed' );
		} finally {
			SourceFilesystem::remove_tree( $temporary );
			wp_delete_file( $package );
			$this->refresh( $declaration->slug );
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
		if ( ThemeDeclaration::LOCAL === $declaration->source ) {
			// Staged beside the target so the final move is a rename; WordPress ignores hidden theme directories.
			$staging = dirname( $target ) . '/.staticberg-theme-' . bin2hex( random_bytes( 8 ) );
			try {
				$this->copy( $local_files, $staging );
				$this->check( $declaration, $staging );
				SourceFilesystem::rename( $staging, $target );
			} finally {
				SourceFilesystem::remove_tree( $staging );
			}
		} else {
			$package = SourcePackage::download( $declaration->package_url(), 'theme_install_failed', $declaration->sha256 );
			try {
				SourcePackage::install( 'theme', $package, $declaration->slug, fn( string $directory ) => $this->check( $declaration, $directory ), false, 'theme_install_failed' );
			} finally {
				wp_delete_file( $package );
			}
		}
		$this->refresh( $declaration->slug );
	}

	/**
	 * Copies a local theme's files into a new directory.
	 *
	 * @param array<string, string> $local_files Files of a local theme.
	 * @param string                $directory   New directory; the caller removes it.
	 * @throws SourceException With code `io_error`.
	 */
	private function copy( array $local_files, string $directory ): void {
		foreach ( $local_files as $relative => $absolute ) {
			SourceFilesystem::copy_file( $absolute, $directory . '/' . $relative );
		}
	}

	/**
	 * Requires a theme's files to be a block theme of the declared version.
	 *
	 * @param ThemeDeclaration $declaration Declared theme.
	 * @param string           $directory   Directory holding the files, not yet installed.
	 * @throws SourceException With code `unsupported_feature` or `theme_install_failed`.
	 */
	private function check( ThemeDeclaration $declaration, string $directory ): void {
		ThemeFiles::assert_block_theme( ThemeFiles::list( $directory ), $this->origin( $declaration ) );
		if ( ThemeDeclaration::WORDPRESS_ORG === $declaration->source ) {
			$version = ThemeFiles::header( SourceFilesystem::read_file( $directory . '/style.css' ), 'Version' );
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
