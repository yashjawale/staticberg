<?php
/**
 * Finds and applies a newer release of the active GitHub theme.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Offers a higher version than the release the theme was installed from, when tags name versions.
 */
final class ThemeUpdate {
	/** Transient holding the last answer, so that opening the dashboard does not ask GitHub every time. */
	private const CACHE = 'staticberg_theme_update';

	/**
	 * Finds a newer version of the active theme.
	 *
	 * @return array{current: string, latest: string, asset: string, assetId: int, repository: string}|null The update, or null when there is none to offer.
	 * @throws SourceException With code `release_not_found` or `github_unreachable` when GitHub could not answer.
	 */
	public function find(): ?array {
		$installed = $this->from_github();

		return null === $installed ? null : ( new GitHubReleases() )->offer( self::CACHE, $installed );
	}

	/**
	 * Replaces the active theme with the version the user confirmed.
	 *
	 * @param string $release  Tag shown to the user.
	 * @param int    $asset_id GitHub's ID of the ZIP file shown to the user.
	 * @throws SourceException With code `no_theme_update`, `release_changed`, or as for {@see ThemeInstaller::install_repository()}.
	 */
	public function apply( string $release, int $asset_id ): void {
		$installed = $this->from_github();
		if ( null === $installed || GitHubReleases::newest_after( $installed->release, array( $release ) ) !== $release ) {
			throw SourceException::create( 'no_theme_update', __( 'The active theme has no such update. Reload the page.', 'staticberg' ) );
		}
		$asset = ( new GitHubReleases() )->confirmed_asset( self::CACHE, $installed, $release, $asset_id );

		( new ThemeInstaller() )->install_repository( $installed->repository, $release, $asset, $installed->slug, true, true );
		delete_transient( self::CACHE );
	}

	/**
	 * Gets the active theme's declaration when it can be updated.
	 *
	 * @return ThemeDeclaration|null Null when it was not installed from GitHub.
	 */
	private function from_github(): ?ThemeDeclaration {
		$record = ( new SiteTheme() )->recorded();

		return ThemeDeclaration::GITHUB === ( $record['source'] ?? '' ) ? ThemeDeclaration::from_array( $record, '' ) : null;
	}
}
