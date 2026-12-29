<?php
/**
 * Relates the running site's theme to a source theme declaration.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Remembers where each theme came from.
 *
 * Records are kept per theme directory, so switching themes by any means (wp-admin, WP-CLI, or
 * Staticberg) and back again still exports the right source for whichever theme is active.
 */
final class SiteTheme {
	/** Option mapping theme directory names to the declaration in its source form. */
	private const OPTION = 'staticberg_themes';

	/**
	 * Determines the declaration export should write.
	 *
	 * A request wins over what is recorded for the active theme. With neither, the active theme is
	 * assumed to come from WordPress.org. The slug and a WordPress.org version come from the active
	 * theme, so a request only says where that theme comes from.
	 *
	 * @param array<string, string>|null $request `source`, plus `repository`, `release`, and optional `asset` for GitHub; null to use the record.
	 * @return ThemeDeclaration Declaration matching the active theme.
	 * @throws SourceException With code `theme_required`, `invalid_file`, `unsupported_feature`, or as for {@see GitHubReleases::pin()}.
	 */
	public function declare( ?array $request ): ThemeDeclaration {
		$theme = wp_get_theme();
		if ( ! $theme->is_block_theme() || $theme->get_stylesheet() !== $theme->get_template() ) {
			throw SourceException::create( 'unsupported_feature', __( 'Source supports block themes without a parent theme. Activate one and export again.', 'staticberg' ) );
		}

		if ( isset( $request['source'] ) ) {
			// The slug is always the active theme's, so it takes precedence over anything in the request.
			$data = array(
				'source' => $request['source'],
				'slug'   => $theme->get_stylesheet(),
			) + $request;
			if ( ThemeDeclaration::WORDPRESS_ORG === $data['source'] ) {
				$data['version'] = (string) $theme->get( 'Version' );
			}

			if ( ThemeDeclaration::GITHUB === $data['source'] ) {
				$data = $this->pinned( $data, $theme );
			}

			return ThemeDeclaration::from_array( $data, '' );
		}

		// GitHub details without a source are ambiguous, so they are refused rather than silently ignored.
		if ( null !== $request ) {
			throw SourceException::create( 'theme_required', __( 'Pass --theme-source=github together with the other theme options.', 'staticberg' ) );
		}

		$record      = $this->record( $theme->get_stylesheet() );
		$declaration = null === $record ? null : ThemeDeclaration::from_array( $record, '' );
		// A WordPress.org release is identified by its version, so the pin follows theme updates.
		if ( null === $declaration || ThemeDeclaration::WORDPRESS_ORG === $declaration->source ) {
			return $this->declare( array( 'source' => ThemeDeclaration::WORDPRESS_ORG ) );
		}

		return $declaration;
	}

	/**
	 * Tells whether an import, theme install, or export has recorded where the active theme comes from.
	 *
	 * @return bool True when there is a record to use.
	 */
	public function has_saved(): bool {
		return null !== $this->record( get_stylesheet() );
	}

	/**
	 * Returns where the active theme was recorded as coming from.
	 *
	 * @return array<string, string>|null Declaration in its source form, or null when nothing is recorded.
	 */
	public function recorded(): ?array {
		return $this->record( get_stylesheet() );
	}

	/**
	 * Requires the declared theme to be active before content is imported.
	 *
	 * Installed files do not show which release they are, so a GitHub theme must be one that Staticberg
	 * installed from the declared ZIP. Import stays offline this way.
	 *
	 * @param ThemeDeclaration      $declaration Declared theme.
	 * @param array<string, string> $files       Local theme files from the source.
	 * @throws SourceException With code `theme_mismatch`.
	 */
	public function assert_active( ThemeDeclaration $declaration, array $files ): void {
		$theme   = wp_get_theme();
		$matches = $theme->get_stylesheet() === $declaration->slug;
		if ( $matches && ThemeDeclaration::WORDPRESS_ORG === $declaration->source ) {
			$matches = (string) $theme->get( 'Version' ) === $declaration->version;
		}
		if ( $matches && ThemeDeclaration::LOCAL === $declaration->source ) {
			$matches = ThemeFiles::digests( $files ) === ThemeFiles::hashes( $theme->get_stylesheet_directory() );
		}
		if ( $matches && ThemeDeclaration::GITHUB === $declaration->source ) {
			$matches = $this->holds( $declaration );
		}

		if ( ! $matches ) {
			throw SourceException::create(
				'theme_mismatch',
				sprintf(
					/* translators: %s: theme slug. */
					__( 'The declared theme "%s" must be installed and active before import. Run "wp staticberg install-theme" with the same --source first.', 'staticberg' ),
					$declaration->slug
				),
				SiteSettingsDocument::PATH
			);
		}
	}

	/**
	 * Tells whether Staticberg recorded an installed theme as coming from the declared release file.
	 *
	 * @param ThemeDeclaration $declaration GitHub declaration.
	 * @return bool True when the recorded ZIP has the declared hash.
	 */
	public function holds( ThemeDeclaration $declaration ): bool {
		return $this->package_hash( $declaration->slug ) === $declaration->sha256;
	}

	/**
	 * Tells whether a theme directory is recorded as installed from GitHub.
	 *
	 * @param string $slug Theme directory name.
	 * @return bool True for a GitHub record.
	 */
	public function is_from_github( string $slug ): bool {
		return ThemeDeclaration::GITHUB === ( $this->record( $slug )['source'] ?? '' );
	}

	/**
	 * Gets the hash of the release file a theme directory was installed from.
	 *
	 * A new release need not change the version header, so a build would otherwise not look out of date.
	 *
	 * @param string $slug Theme directory name.
	 * @return string SHA-256, or an empty string for any other theme.
	 */
	public function package_hash( string $slug ): string {
		return (string) ( $this->record( $slug )['sha256'] ?? '' );
	}

	/**
	 * Records where an installed theme came from, replacing any earlier record for its directory.
	 *
	 * @param ThemeDeclaration $declaration Declared theme.
	 */
	public function save( ThemeDeclaration $declaration ): void {
		$records                       = (array) get_option( self::OPTION, array() );
		$records[ $declaration->slug ] = $declaration->to_array();
		update_option( self::OPTION, $records, false );
	}

	/**
	 * Drops the record of a deleted theme, so another one in the same directory starts fresh.
	 *
	 * @param string $slug    Theme directory that was deleted.
	 * @param bool   $deleted Whether deleting it worked.
	 */
	public function forget( string $slug, bool $deleted ): void {
		$records = (array) get_option( self::OPTION, array() );
		if ( $deleted && isset( $records[ $slug ] ) ) {
			unset( $records[ $slug ] );
			update_option( self::OPTION, $records, false );
		}
	}

	/**
	 * Adds the file and hash that pin a GitHub request, which only names a release.
	 *
	 * @param array<string, string> $data  Request with the active theme's `slug`.
	 * @param \WP_Theme             $theme Active theme.
	 * @return array<string, string> Full declaration, or the request unchanged when it names no release to look up.
	 * @throws SourceException As for {@see GitHubReleases::pin()}.
	 */
	private function pinned( array $data, \WP_Theme $theme ): array {
		$repository = $data['repository'] ?? '';
		$release    = $data['release'] ?? '';
		$asset      = $data['asset'] ?? '';
		if ( '' === $repository || '' === $release || isset( $data['sha256'] ) ) {
			return $data;
		}

		// Repeating what is recorded needs no download.
		$recorded = $this->record( $theme->get_stylesheet() ) ?? array();
		if ( ( $recorded['repository'] ?? '' ) === $repository && ( $recorded['release'] ?? '' ) === $release
			&& ( '' === $asset || $asset === $recorded['asset'] ) ) {
			return $recorded;
		}
		$pin = ( new GitHubReleases() )->pin( $repository, $release, $asset, $theme->get_stylesheet(), 'theme_install_failed' );

		return array(
			'asset'  => $pin['asset'],
			'sha256' => $pin['sha256'],
		) + $data;
	}

	/**
	 * Looks up the record of one theme directory.
	 *
	 * @param string $slug Theme directory name.
	 * @return array<string, string>|null Declaration in its source form, or null when nothing is recorded.
	 */
	private function record( string $slug ): ?array {
		return ( (array) get_option( self::OPTION, array() ) )[ $slug ] ?? null;
	}
}
