<?php
/**
 * Finds and applies newer releases of active GitHub plugins.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Offers an update only for a plugin installed from GitHub whose release tag names a version.
 */
final class PluginUpdate {
	/** Prefix of the transients holding the last answers, so that opening the dashboard does not ask GitHub every time. */
	private const CACHE = 'staticberg_plugin_update_';

	/**
	 * Finds newer versions of the active plugins.
	 *
	 * @return array{updates: list<array{slug: string, name: string, current: string, latest: string, asset: string, assetId: int, repository: string}>, error: string} The updates, and why GitHub could not be asked about some plugin.
	 */
	public function find(): array {
		$updates = array();
		$error   = '';
		foreach ( $this->from_github() as $slug => $plugin ) {
			$declaration = $plugin['declaration'];
			// Keyed by what is installed, so an answer about an earlier release is not reused.
			$key    = $declaration->repository . ' ' . $declaration->release . ' ' . $declaration->asset;
			$cached = get_transient( self::CACHE . $slug );
			if ( ! is_array( $cached ) || $cached['key'] !== $key ) {
				try {
					$cached = array(
						'key'   => $key,
						'newer' => ( new GitHubReleases() )->newer( $declaration->repository, $declaration->release, $declaration->asset, $slug ),
					);
				} catch ( SourceException $exception ) {
					$error = $exception->get_explanation();
					// An unreachable GitHub, or a used-up request limit, would fail for the other plugins too.
					if ( 'github_unreachable' === $exception->get_error_code() ) {
						break;
					}
					continue;
				}
				set_transient( self::CACHE . $slug, $cached, 12 * HOUR_IN_SECONDS );
			}
			$newer = $cached['newer'];
			if ( null !== $newer ) {
				$updates[] = array(
					'slug'       => $slug,
					'name'       => $plugin['name'],
					'current'    => $declaration->release,
					'latest'     => $newer['release'],
					'asset'      => $newer['asset'],
					'assetId'    => $newer['id'],
					'repository' => $declaration->repository,
				);
			}
		}

		return array(
			'updates' => $updates,
			'error'   => $error,
		);
	}

	/**
	 * Replaces a plugin with the version the user confirmed.
	 *
	 * @param string $slug     Plugin directory name.
	 * @param string $release  Tag shown to the user.
	 * @param int    $asset_id GitHub's ID of the ZIP file shown to the user.
	 * @throws SourceException With code `no_plugin_update`, `release_changed`, or as for {@see PluginInstaller::install_repository()}.
	 */
	public function apply( string $slug, string $release, int $asset_id ): void {
		$declaration = $this->from_github()[ $slug ]['declaration'] ?? null;
		if ( null === $declaration || GitHubReleases::newest_after( $declaration->release, array( $release ) ) !== $release ) {
			throw SourceException::create( 'no_plugin_update', __( 'The plugin has no such update. Reload the page.', 'staticberg' ) );
		}
		// A file uploaded again gets a new ID, so this refuses one that replaced what was shown.
		$asset = array_search( $asset_id, ( new GitHubReleases() )->assets( $declaration->repository, $release ), true );
		if ( false === $asset ) {
			delete_transient( self::CACHE . $slug );
			throw SourceException::create( 'release_changed', __( 'The release’s file is no longer the one that was shown. Reload the page and check it again.', 'staticberg' ) );
		}

		( new PluginInstaller() )->install_repository( $declaration->repository, $release, (string) $asset, $slug, true, true );
		delete_transient( self::CACHE . $slug );
	}

	/**
	 * Lists the active plugins that can be updated: those installed from GitHub.
	 *
	 * @return array<string, array{name: string, declaration: PluginDeclaration}> Plugins by directory name.
	 */
	private function from_github(): array {
		$plugins = array();
		foreach ( ( new SitePlugins() )->describe() as $plugin ) {
			if ( PluginDeclaration::GITHUB === ( $plugin['declaration']->source ?? '' ) ) {
				$plugins[ $plugin['slug'] ] = array(
					'name'        => $plugin['name'],
					'declaration' => $plugin['declaration'],
				);
			}
		}

		return $plugins;
	}
}
