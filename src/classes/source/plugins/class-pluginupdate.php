<?php
/**
 * Finds and applies newer tags of active GitHub plugins.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Offers an update only for an unchanged GitHub plugin whose record names the tag its commit came from.
 */
final class PluginUpdate {
	/** Prefix of the transients holding the last answers, so that opening the dashboard does not ask GitHub every time. */
	private const CACHE = 'staticberg_plugin_update_';

	/**
	 * Finds newer versions of the active plugins.
	 *
	 * @return array{updates: list<array{slug: string, name: string, current: string, latest: string, commit: string, repository: string, currentCommit: string}>, error: string} The updates, and why GitHub could not be asked about some plugin.
	 */
	public function find(): array {
		$updates = array();
		$error   = '';
		foreach ( $this->tagged() as $slug => $plugin ) {
			$declaration = $plugin['declaration'];
			// Keyed by what is installed, so an answer about an earlier tag is not reused.
			$key    = $declaration->repository . ' ' . $declaration->ref;
			$cached = get_transient( self::CACHE . $slug );
			if ( ! is_array( $cached ) || $cached['key'] !== $key ) {
				try {
					$releases = new GitHubTags();
					$latest   = GitHubTags::newest_after( $declaration->ref, $releases->tags( $declaration->repository ) );
					$cached   = array(
						'key'    => $key,
						'latest' => $latest,
						'commit' => '' === $latest ? '' : $releases->resolve( $declaration->repository, $latest ),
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
			if ( '' !== $cached['latest'] ) {
				$updates[] = array(
					'slug'          => $slug,
					'name'          => $plugin['name'],
					'current'       => $declaration->ref,
					'latest'        => $cached['latest'],
					'commit'        => $cached['commit'],
					'repository'    => $declaration->repository,
					'currentCommit' => $declaration->commit,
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
	 * @param string $slug   Plugin directory name.
	 * @param string $ref    Tag shown to the user.
	 * @param string $commit Commit shown to the user.
	 * @throws SourceException With code `no_plugin_update`, `ref_moved`, or as for {@see PluginInstaller::install_repository()}.
	 */
	public function apply( string $slug, string $ref, string $commit ): void {
		$declaration = $this->tagged()[ $slug ]['declaration'] ?? null;
		if ( null === $declaration || GitHubTags::newest_after( $declaration->ref, array( $ref ) ) !== $ref ) {
			throw SourceException::create( 'no_plugin_update', __( 'The plugin has no such update. Reload the page.', 'staticberg' ) );
		}
		// GitHub also serves a fork's commits under the parent repository, so a commit is only taken from the tag itself.
		if ( ( new GitHubTags() )->resolve( $declaration->repository, $ref ) !== $commit ) {
			delete_transient( self::CACHE . $slug );
			throw SourceException::create( 'ref_moved', __( 'The tag now points to different code than what was shown. Reload the page and check it again.', 'staticberg' ) );
		}

		( new PluginInstaller() )->install_repository( $declaration->repository, $commit, $declaration->subdirectory, $slug, true, $ref, true );
		delete_transient( self::CACHE . $slug );
	}

	/**
	 * Lists the active plugins that can be updated: unchanged GitHub installs that record their tag.
	 *
	 * @return array<string, array{name: string, declaration: PluginDeclaration}> Plugins by directory name.
	 */
	private function tagged(): array {
		$plugins = array();
		foreach ( ( new SitePlugins() )->describe() as $plugin ) {
			// Only a GitHub declaration has a ref.
			if ( '' !== ( $plugin['declaration']->ref ?? '' ) ) {
				$plugins[ $plugin['slug'] ] = array(
					'name'        => $plugin['name'],
					'declaration' => $plugin['declaration'],
				);
			}
		}

		return $plugins;
	}
}
