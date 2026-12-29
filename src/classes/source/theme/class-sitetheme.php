<?php
/**
 * Relates the running site's theme to a source theme declaration.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Remembers where each theme came from, and refuses records that no longer describe its files.
 *
 * Records are kept per theme directory, so switching themes by any means (wp-admin, WP-CLI, or
 * Staticberg) and back again still exports the right source for whichever theme is active.
 */
final class SiteTheme {
	/**
	 * Option mapping theme directory names to `theme`, the declaration in its source form; `files`, a
	 * fingerprint of a GitHub theme's files (empty for other sources); and `verified`, whether those files
	 * were compared with the declared package.
	 *
	 * @var string
	 */
	private const OPTION = 'staticberg_themes';

	/** Option mapping theme directory names to the SHA-256 of the release file they were last replaced with. */
	private const REPLACED_OPTION = 'staticberg_replaced_themes';

	/**
	 * Determines the declaration export should write.
	 *
	 * A request wins over what is recorded for the active theme. With neither, the active theme is
	 * assumed to come from WordPress.org. The slug and a WordPress.org version come from the active
	 * theme, so a request only says where that theme comes from.
	 *
	 * @param array<string, string>|null $request `source`, plus `repository`, `release`, and optional `asset` for GitHub; null to use the record.
	 * @return ThemeDeclaration Declaration matching the active theme.
	 * @throws SourceException With code `theme_required`, `theme_mismatch`, `invalid_file`, `unsupported_feature`, or as for {@see GitHubReleases::pin()}.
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
		$declaration = null === $record ? null : ThemeDeclaration::from_array( $record['theme'], '' );
		// A WordPress.org release is identified by its version, so the pin follows theme updates.
		if ( null === $declaration || ThemeDeclaration::WORDPRESS_ORG === $declaration->source ) {
			return $this->declare( array( 'source' => ThemeDeclaration::WORDPRESS_ORG ) );
		}
		// The directory may since have been edited or filled with another theme, which the release does not describe.
		if ( ThemeDeclaration::GITHUB === $declaration->source && $this->fingerprint( $theme ) !== $record['files'] ) {
			throw SourceException::create(
				'theme_mismatch',
				sprintf(
					/* translators: 1: theme slug, 2: release tag. */
					__( 'The files of the theme "%1$s" have changed since it was recorded as GitHub release %2$s. Pass --theme-source to say where the active theme comes from now.', 'staticberg' ),
					$declaration->slug,
					$declaration->release
				)
			);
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
		return $this->record( get_stylesheet() )['theme'] ?? null;
	}

	/**
	 * Requires the declared theme to be active before content is imported.
	 *
	 * Installed files do not show which release they are, so a GitHub theme must be one that theme
	 * install compared with that release and that has not changed since. Import stays offline this way.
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
		if ( $matches && ThemeDeclaration::GITHUB === $declaration->source && ! $this->is_verified( $declaration ) ) {
			throw SourceException::create(
				'theme_mismatch',
				sprintf(
					/* translators: %s: theme slug. */
					__( 'The active theme "%s" has not been checked against the declared GitHub release, or has changed since. Run "wp staticberg install-theme" with the same --source, which compares them.', 'staticberg' ),
					$declaration->slug
				),
				SiteSettingsDocument::PATH
			);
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
	 * Tells whether an installed theme is an untouched GitHub install, whose files can be fetched again.
	 *
	 * @param string $slug Theme directory name.
	 * @return bool True when theme install checked a release and the files have not changed since.
	 */
	public function is_untouched_github_theme( string $slug ): bool {
		$record = $this->record( $slug );
		// Checked before comparing, which means reading every file of the theme.
		if ( empty( $record['verified'] ) || ThemeDeclaration::GITHUB !== $record['theme']['source'] ) {
			return false;
		}
		try {
			return $this->fingerprint( wp_get_theme( $slug ) ) === $record['files'];
		} catch ( SourceException $exception ) {
			// A symlink or unreadable file means the folder is not what was installed. This runs on admin pages, which must still load.
			return false;
		}
	}

	/**
	 * Records where an installed theme came from, replacing any earlier record for its directory.
	 *
	 * @param ThemeDeclaration $declaration Declaration describing the files now installed.
	 * @param bool             $verified    Whether the caller compared the installed files with the declared package.
	 */
	public function save( ThemeDeclaration $declaration, bool $verified = false ): void {
		$records                       = (array) get_option( self::OPTION, array() );
		$records[ $declaration->slug ] = array(
			'theme'    => $declaration->to_array(),
			'files'    => ThemeDeclaration::GITHUB === $declaration->source ? $this->fingerprint( wp_get_theme( $declaration->slug ) ) : '',
			// Repeating a record, as export does, keeps an earlier check of the same files; a new claim has none.
			'verified' => $verified || $this->is_verified( $declaration ),
		);
		update_option( self::OPTION, $records, false );
	}

	/**
	 * Remembers that an installed theme's files were swapped for another release.
	 *
	 * The theme's version number need not change with its code, so a build would otherwise not look out of date.
	 *
	 * @param string $slug   Theme directory name.
	 * @param string $sha256 Hash of the release file now installed.
	 */
	public function mark_replaced( string $slug, string $sha256 ): void {
		$replaced          = (array) get_option( self::REPLACED_OPTION, array() );
		$replaced[ $slug ] = $sha256;
		update_option( self::REPLACED_OPTION, $replaced, false );
	}

	/**
	 * Gets the hash of the release file an installed theme was last replaced with.
	 *
	 * @param string $slug Theme directory name.
	 * @return string SHA-256, or an empty string when the theme was never replaced.
	 */
	public function replaced_package( string $slug ): string {
		return (string) ( ( (array) get_option( self::REPLACED_OPTION, array() ) )[ $slug ] ?? '' );
	}

	/**
	 * Tells whether theme install compared this declaration with the files that are installed now.
	 *
	 * @param ThemeDeclaration $declaration Declared theme.
	 * @return bool True when the record is verified and still describes the files.
	 */
	private function is_verified( ThemeDeclaration $declaration ): bool {
		$record = $this->record( $declaration->slug );

		return ! empty( $record['verified'] )
			&& $record['theme'] === $declaration->to_array()
			&& ( ThemeDeclaration::GITHUB !== $declaration->source || $this->fingerprint( wp_get_theme( $declaration->slug ) ) === $record['files'] );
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

		// Saying again where the same files come from needs no download.
		$record   = $this->record( $theme->get_stylesheet() );
		$recorded = $record['theme'] ?? array();
		if ( ( $recorded['repository'] ?? '' ) === $repository && ( $recorded['release'] ?? '' ) === $release
			&& ( '' === $asset || $asset === $recorded['asset'] ) && $this->fingerprint( $theme ) === $record['files'] ) {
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
	 * @return array{theme: array<string, string>, files: string, verified: bool}|null The record, or null when there is none.
	 */
	private function record( string $slug ): ?array {
		return ( (array) get_option( self::OPTION, array() ) )[ $slug ] ?? null;
	}

	/**
	 * Summarizes a theme's files so a later change to them can be detected.
	 *
	 * @param \WP_Theme $theme Installed theme.
	 * @return string SHA-256 of the file paths and their hashes.
	 */
	private function fingerprint( \WP_Theme $theme ): string {
		return hash( 'sha256', (string) wp_json_encode( ThemeFiles::hashes( $theme->get_stylesheet_directory() ) ) );
	}
}
