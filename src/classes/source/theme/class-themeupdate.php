<?php
/**
 * Finds and applies a newer tag of the active GitHub theme.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Offers an update only for a theme whose record names the tag its commit came from.
 */
final class ThemeUpdate {
	/** Transient holding the last answer, so that opening the dashboard does not ask GitHub every time. */
	private const CACHE = 'staticberg_theme_update';

	/**
	 * Takes WordPress's own update offers away from themes installed from a GitHub tag.
	 *
	 * WordPress matches themes by folder name, so it can offer wordpress.org's theme of the same name. Applying
	 * that, by hand or automatically, would replace the pinned code. The dashboard offers newer tags instead.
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
			if ( $site->is_tagged_git_theme( (string) $slug ) ) {
				unset( $updates->response[ $slug ] );
			}
		}

		return $updates;
	}

	/**
	 * Finds a newer version of the active theme.
	 *
	 * @return array{current: string, latest: string, commit: string, repository: string, currentCommit: string}|null The update, or null when there is none to offer.
	 * @throws SourceException With code `ref_not_found` or `github_unreachable` when GitHub could not answer.
	 */
	public function find(): ?array {
		$record = ( new SiteTheme() )->recorded();
		if ( null === $record || ! isset( $record['ref'] ) ) {
			return null;
		}
		// Keyed by what is installed, so an answer about an earlier tag or another theme is not reused.
		$key    = $record['repository'] . ' ' . $record['ref'];
		$cached = get_transient( self::CACHE );
		if ( ! is_array( $cached ) || $cached['key'] !== $key ) {
			$releases = new ThemeReleases();
			$latest   = ThemeReleases::newest_after( $record['ref'], $releases->tags( $record['repository'] ) );
			$cached   = array(
				'key'    => $key,
				'latest' => $latest,
				'commit' => '' === $latest ? '' : $releases->resolve( $record['repository'], $latest ),
			);
			set_transient( self::CACHE, $cached, 12 * HOUR_IN_SECONDS );
		}

		return '' === $cached['latest'] ? null : array(
			'current'       => $record['ref'],
			'latest'        => $cached['latest'],
			'commit'        => $cached['commit'],
			'repository'    => $record['repository'],
			'currentCommit' => $record['commit'],
		);
	}

	/**
	 * Replaces the active theme with the version the user confirmed.
	 *
	 * @param string $ref    Tag shown to the user.
	 * @param string $commit Commit shown to the user.
	 * @throws SourceException With code `no_theme_update`, `ref_moved`, or as for {@see ThemeInstaller::install_repository()}.
	 */
	public function apply( string $ref, string $commit ): void {
		$record = ( new SiteTheme() )->recorded();
		if ( null === $record || ! isset( $record['ref'] ) || ThemeReleases::newest_after( $record['ref'], array( $ref ) ) !== $ref ) {
			throw SourceException::create( 'no_theme_update', __( 'The active theme has no such update. Reload the page.', 'staticberg' ) );
		}
		// GitHub also serves a fork's commits under the parent repository, so a commit is only taken from the tag itself.
		if ( ( new ThemeReleases() )->resolve( $record['repository'], $ref ) !== $commit ) {
			delete_transient( self::CACHE );
			throw SourceException::create( 'ref_moved', __( 'The tag now points to different code than what was shown. Reload the page and check it again.', 'staticberg' ) );
		}

		( new ThemeInstaller() )->install_repository( $record['repository'], $commit, $record['subdirectory'] ?? '', $record['slug'], true, true, $ref );
		delete_transient( self::CACHE );
	}
}
