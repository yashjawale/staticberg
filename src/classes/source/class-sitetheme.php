<?php
/**
 * Relates the running site's theme to a source theme declaration.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Remembers the declaration between import and export, and refuses declarations that do not describe the active theme.
 */
final class SiteTheme {
	/**
	 * Option holding the declaration in its source form.
	 *
	 * @var string
	 */
	private const OPTION = 'staticberg_theme';

	/**
	 * Determines the declaration export should write.
	 *
	 * A request wins over the saved declaration. With neither, the active theme is assumed to come from
	 * WordPress.org. The slug and a WordPress.org version come from the active theme, so a request only
	 * says where that theme comes from.
	 *
	 * @param array<string, string>|null $request `source`, plus `repository`, `commit`, and optional `subdirectory` for Git; null to reuse the saved declaration.
	 * @return ThemeDeclaration Declaration matching the active theme.
	 * @throws SourceException With code `theme_required`, `theme_mismatch`, `invalid_file`, or `unsupported_feature`.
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

			return ThemeDeclaration::from_array( $data, '' );
		}

		// Git details without a source are ambiguous, so they are refused rather than silently ignored.
		if ( null !== $request ) {
			throw SourceException::create( 'theme_required', __( 'Pass --theme-source=git together with the other theme options.', 'staticberg' ) );
		}
		if ( ! $this->has_saved() ) {
			return $this->declare( array( 'source' => ThemeDeclaration::WORDPRESS_ORG ) );
		}
		$saved       = get_option( self::OPTION );
		$declaration = ThemeDeclaration::from_array( $saved, '' );
		// A stale pin would rebuild a different theme than the one this content was edited with.
		if ( $declaration->slug !== $theme->get_stylesheet() || ( ThemeDeclaration::WORDPRESS_ORG === $declaration->source && (string) $theme->get( 'Version' ) !== $declaration->version ) ) {
			throw SourceException::create(
				'theme_mismatch',
				sprintf(
					/* translators: 1: active theme slug and version, 2: declared theme slug and version. */
					__( 'The active theme (%1$s) is not the declared theme (%2$s). Pass --theme-source again to declare the active theme.', 'staticberg' ),
					trim( $theme->get_stylesheet() . ' ' . $theme->get( 'Version' ) ),
					trim( $declaration->slug . ' ' . $declaration->version )
				)
			);
		}

		return $declaration;
	}

	/**
	 * Tells whether an import, theme install, or export has recorded a declaration.
	 *
	 * @return bool True when there is one to reuse.
	 */
	public function has_saved(): bool {
		return is_array( get_option( self::OPTION ) );
	}

	/**
	 * Requires the declared theme to be active before content is imported.
	 *
	 * A Git commit cannot be checked from installed files; installing through Staticberg is what verifies it.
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
	 * Remembers a declaration for the next export.
	 *
	 * @param ThemeDeclaration $declaration Declaration.
	 */
	public function save( ThemeDeclaration $declaration ): void {
		update_option( self::OPTION, $declaration->to_array(), false );
	}
}
