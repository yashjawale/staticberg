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
	 * Takes WordPress's own update offers away from themes installed from a GitHub release.
	 *
	 * WordPress matches themes by folder name, so it can offer wordpress.org's theme of the same name. Applying
	 * that, by hand or automatically, would replace the pinned code. The dashboard offers newer releases instead.
	 *
	 * @param mixed $updates Value of the `update_themes` site transient.
	 * @return mixed The same value, without offers for those themes.
	 */
	public function hide_other_offers( mixed $updates ): mixed {
		if ( ! is_object( $updates ) || empty( $updates->response ) ) {
			return $updates;
		}
		$site = new SiteTheme();
		foreach ( array_keys( $updates->response ) as $slug ) {
			if ( $site->is_untouched_github_theme( (string) $slug ) ) {
				unset( $updates->response[ $slug ] );
			}
		}

		return $updates;
	}

	/**
	 * Finds a newer version of the active theme.
	 *
	 * @return array{current: string, latest: string, asset: string, assetId: int, repository: string}|null The update, or null when there is none to offer.
	 * @throws SourceException With code `release_not_found` or `github_unreachable` when GitHub could not answer.
	 */
	public function find(): ?array {
		$record = ( new SiteTheme() )->recorded();
		if ( null === $record || ThemeDeclaration::GITHUB !== $record['source'] ) {
			return null;
		}
		// Keyed by what is installed, so an answer about an earlier release or another theme is not reused.
		$key    = $record['repository'] . ' ' . $record['release'] . ' ' . $record['asset'];
		$cached = get_transient( self::CACHE );
		if ( ! is_array( $cached ) || $cached['key'] !== $key ) {
			$cached = array(
				'key'   => $key,
				'newer' => ( new GitHubReleases() )->newer( $record['repository'], $record['release'], $record['asset'], $record['slug'] ),
			);
			set_transient( self::CACHE, $cached, 12 * HOUR_IN_SECONDS );
		}
		$newer = $cached['newer'];

		return null === $newer ? null : array(
			'current'    => $record['release'],
			'latest'     => $newer['release'],
			'asset'      => $newer['asset'],
			'assetId'    => $newer['id'],
			'repository' => $record['repository'],
		);
	}

	/**
	 * Replaces the active theme with the version the user confirmed.
	 *
	 * @param string $release  Tag shown to the user.
	 * @param int    $asset_id GitHub's ID of the ZIP file shown to the user.
	 * @throws SourceException With code `no_theme_update`, `release_changed`, or as for {@see ThemeInstaller::install_repository()}.
	 */
	public function apply( string $release, int $asset_id ): void {
		$record = ( new SiteTheme() )->recorded();
		if ( null === $record || ThemeDeclaration::GITHUB !== $record['source'] || GitHubReleases::newest_after( $record['release'], array( $release ) ) !== $release ) {
			throw SourceException::create( 'no_theme_update', __( 'The active theme has no such update. Reload the page.', 'staticberg' ) );
		}
		// A file uploaded again gets a new ID, so this refuses one that replaced what was shown.
		$asset = array_search( $asset_id, ( new GitHubReleases() )->assets( $record['repository'], $release ), true );
		if ( false === $asset ) {
			delete_transient( self::CACHE );
			throw SourceException::create( 'release_changed', __( 'The release’s file is no longer the one that was shown. Reload the page and check it again.', 'staticberg' ) );
		}

		( new ThemeInstaller() )->install_repository( $record['repository'], $release, (string) $asset, $record['slug'], true, true );
		delete_transient( self::CACHE );
	}
}
