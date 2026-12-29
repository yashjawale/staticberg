<?php
/**
 * Looks up a GitHub repository's releases.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Asks GitHub which ZIP files a theme's or plugin's releases have, and pins one of them.
 *
 * Only authoring uses this. Import and build download the declared file and never ask. Requests are anonymous,
 * so GitHub allows 60 an hour from one address.
 */
final class GitHubReleases {
	/**
	 * Finds a release's ZIP file and reads what pinning it needs.
	 *
	 * @param string $repository GitHub repository URL.
	 * @param string $release    Tag of the release.
	 * @param string $asset      Name of the ZIP file; empty when the release has only one, or one named after the repository or slug.
	 * @param string $slug       Directory the caller installs into, or empty when it has none yet.
	 * @param string $error_code Code of a failed download.
	 * @return array{source: string, slug: string, repository: string, release: string, asset: string, sha256: string} A theme or plugin declaration.
	 * @throws SourceException With code `invalid_file`, `release_not_found`, `release_asset`, `github_unreachable`, or the given code.
	 */
	public function pin( string $repository, string $release, string $asset, string $slug, string $error_code ): array {
		$names = array_keys( $this->assets( $repository, $release ) );
		$name  = (string) preg_replace( '/\.git$/', '', basename( $repository ) );
		if ( '' === $asset ) {
			$asset = self::choose_asset( $names, array( $slug . '.zip', $name . '.zip' ) );
		}
		if ( ! in_array( $asset, $names, true ) ) {
			throw SourceException::create(
				'release_asset',
				array() === $names
					? __( 'This release has no ZIP file attached to it. GitHub’s own "Source code" downloads are not used.', 'staticberg' )
					: sprintf(
						/* translators: %s: comma-separated file names. */
						__( 'Name which of the release’s ZIP files to use: %s.', 'staticberg' ),
						implode( ', ', $names )
					),
				$repository
			);
		}

		$package = SourcePackage::download( GitHubPin::url( $repository, $release, $asset ), $error_code );
		try {
			if ( '' === $slug ) {
				// The ZIP's own folder is what the theme or plugin expects to be called, unless it carries the version.
				$folder = SourcePackage::wrapper( $package );
				$slug   = '' === $folder || str_contains( $folder, ltrim( $release, 'v' ) ) ? $name : $folder;
			}

			return array(
				'source'     => ThemeDeclaration::GITHUB,
				'slug'       => $slug,
				'repository' => $repository,
				'release'    => $release,
				'asset'      => $asset,
				'sha256'     => (string) hash_file( 'sha256', $package ),
			);
		} finally {
			wp_delete_file( $package );
		}
	}

	/**
	 * Lists the ZIP files of one release.
	 *
	 * @param string $repository GitHub repository URL.
	 * @param string $release    Tag of the release.
	 * @return array<string, int> Asset ID by file name.
	 * @throws SourceException With code `invalid_file`, `release_not_found`, or `github_unreachable`.
	 */
	public function assets( string $repository, string $release ): array {
		if ( ! GitHubPin::is_tag_name( $release ) ) {
			throw SourceException::create( 'invalid_file', __( 'The release must be a plain tag name such as "v1.2.0".', 'staticberg' ) );
		}
		$data = $this->get( $repository, 'releases/tags/' . implode( '/', array_map( 'rawurlencode', explode( '/', $release ) ) ) );

		return self::zips( $data );
	}

	/**
	 * Finds the highest version released after the current one that has a ZIP file to move to.
	 *
	 * @param string $repository GitHub repository URL.
	 * @param string $release    Tag in use.
	 * @param string $asset      ZIP file in use.
	 * @param string $slug       Directory it is installed in.
	 * @return array{release: string, asset: string, id: int}|null The update, or null when there is none.
	 * @throws SourceException With code `invalid_file`, `release_not_found`, or `github_unreachable`.
	 */
	public function newer( string $repository, string $release, string $asset, string $slug ): ?array {
		$found = array();
		// The newest releases come first, so one page holds any that could be an update.
		foreach ( $this->get( $repository, 'releases?per_page=100' ) as $data ) {
			$tag = (string) ( $data['tag_name'] ?? '' );
			if ( ! empty( $data['draft'] ) || ! empty( $data['prerelease'] ) || ! GitHubPin::is_tag_name( $tag ) ) {
				continue;
			}
			$assets = self::zips( $data );
			// Built files are often named after their version, so that name is tried first.
			$versioned = str_replace( ltrim( $release, 'v' ), ltrim( $tag, 'v' ), $asset );
			$chosen    = self::choose_asset( array_keys( $assets ), array( $versioned, $asset, $slug . '.zip' ) );
			if ( '' !== $chosen ) {
				$found[ $tag ] = array(
					'release' => $tag,
					'asset'   => $chosen,
					'id'      => $assets[ $chosen ],
				);
			}
		}

		return $found[ self::newest_after( $release, array_map( 'strval', array_keys( $found ) ) ) ] ?? null;
	}

	/**
	 * Finds the update to offer for an installed release, asking GitHub at most twice a day.
	 *
	 * @param string                             $cache     Transient holding the last answer.
	 * @param ThemeDeclaration|PluginDeclaration $installed GitHub declaration of what is installed.
	 * @return array{current: string, latest: string, asset: string, assetId: int, repository: string}|null The update, or null when there is none.
	 * @throws SourceException As for {@see self::newer()}.
	 */
	public function offer( string $cache, ThemeDeclaration|PluginDeclaration $installed ): ?array {
		// Keyed by what is installed, so an answer about an earlier release or another theme is not reused.
		$key    = $installed->repository . ' ' . $installed->release . ' ' . $installed->asset;
		$cached = get_transient( $cache );
		if ( ! is_array( $cached ) || $cached['key'] !== $key ) {
			$cached = array(
				'key'   => $key,
				'newer' => $this->newer( $installed->repository, $installed->release, $installed->asset, $installed->slug ),
			);
			set_transient( $cache, $cached, 12 * HOUR_IN_SECONDS );
		}
		$newer = $cached['newer'];

		return null === $newer ? null : array(
			'current'    => $installed->release,
			'latest'     => $newer['release'],
			'asset'      => $newer['asset'],
			'assetId'    => $newer['id'],
			'repository' => $installed->repository,
		);
	}

	/**
	 * Gets the name of the ZIP file the user confirmed, refusing one that replaced it since.
	 *
	 * @param string                             $cache     Transient of the offer, dropped on refusal.
	 * @param ThemeDeclaration|PluginDeclaration $installed GitHub declaration of what is installed.
	 * @param string                             $release   Tag shown to the user.
	 * @param int                                $asset_id  GitHub's ID of the file shown to the user.
	 * @return string File name.
	 * @throws SourceException With code `release_changed`, or as for {@see self::assets()}.
	 */
	public function confirmed_asset( string $cache, ThemeDeclaration|PluginDeclaration $installed, string $release, int $asset_id ): string {
		// A file uploaded again gets a new ID.
		$asset = array_search( $asset_id, $this->assets( $installed->repository, $release ), true );
		if ( false === $asset ) {
			delete_transient( $cache );
			throw SourceException::create( 'release_changed', __( 'The release’s file is no longer the one that was shown. Reload the page and check it again.', 'staticberg' ) );
		}

		return (string) $asset;
	}

	/**
	 * Picks one of a release's ZIP files.
	 *
	 * @param string[] $names     The release's ZIP files.
	 * @param string[] $preferred Names to look for, best first.
	 * @return string A preferred name, or the only file, or an empty string when neither settles it.
	 */
	public static function choose_asset( array $names, array $preferred ): string {
		$matches = array_values( array_intersect( $preferred, $names ) );
		if ( array() !== $matches ) {
			return $matches[0];
		}

		return 1 === count( $names ) ? (string) reset( $names ) : '';
	}

	/**
	 * Picks the highest version tag above the current one.
	 *
	 * Only plain versions such as `v1.3.0` or `1.3.0` count, which leaves out pre-releases and tags that
	 * name something else, such as one theme of several in a repository.
	 *
	 * @param string   $current Tag in use.
	 * @param string[] $tags    Tags to choose from.
	 * @return string Newer tag, or an empty string when there is none or `$current` is not a version.
	 */
	public static function newest_after( string $current, array $tags ): string {
		$newest  = '';
		$highest = self::version( $current );
		if ( '' === $highest ) {
			return '';
		}
		foreach ( $tags as $tag ) {
			$version = self::version( $tag );
			if ( '' !== $version && version_compare( $version, $highest, '>' ) ) {
				$newest  = $tag;
				$highest = $version;
			}
		}

		return $newest;
	}

	/**
	 * Reads the version number a tag names.
	 *
	 * @param string $tag Tag name.
	 * @return string Version without a leading "v" or trailing ".0", or an empty string for another kind of tag.
	 */
	private static function version( string $tag ): string {
		if ( ! preg_match( '/^v?(\d+(?:\.\d+)*)$/D', $tag, $match ) ) {
			return '';
		}

		// version_compare() ranks "1.2.0" above "1.2", although they name the same release.
		return (string) preg_replace( '/(\.0+)+$/', '', $match[1] );
	}

	/**
	 * Reads the ZIP files from GitHub's description of a release.
	 *
	 * @param array<mixed> $release Decoded release.
	 * @return array<string, int> Asset ID by file name.
	 */
	private static function zips( array $release ): array {
		$zips = array();
		foreach ( (array) ( $release['assets'] ?? array() ) as $asset ) {
			$name = (string) ( $asset['name'] ?? '' );
			// An asset whose upload did not finish has another state and cannot be downloaded.
			if ( 'uploaded' === ( $asset['state'] ?? '' ) && GitHubPin::is_asset_name( $name ) ) {
				$zips[ $name ] = (int) ( $asset['id'] ?? 0 );
			}
		}

		return $zips;
	}

	/**
	 * Requests something about a repository from GitHub's REST API.
	 *
	 * @param string $repository GitHub repository URL.
	 * @param string $path       Path below the repository, already encoded.
	 * @return array<mixed> Decoded answer.
	 * @throws SourceException With code `invalid_file`, `release_not_found`, or `github_unreachable`.
	 */
	private function get( string $repository, string $path ): array {
		$parts = GitHubPin::repository_parts( $repository );
		if ( null === $parts ) {
			throw SourceException::create( 'invalid_file', __( 'The repository must be a GitHub URL such as "https://github.com/owner/name".', 'staticberg' ) );
		}
		$response = wp_remote_get(
			sprintf( 'https://api.github.com/repos/%s/%s/%s', $parts[0], $parts[1], $path ),
			array(
				'headers' => array( 'Accept' => 'application/vnd.github+json' ),
				'timeout' => 15,
			)
		);
		if ( is_wp_error( $response ) ) {
			throw $this->unreachable( $repository );
		}
		$status = wp_remote_retrieve_response_code( $response );
		// GitHub answers 404 for a release it does not have, and for a repository that is missing or private.
		if ( 404 === $status ) {
			throw SourceException::create( 'release_not_found', __( 'GitHub has no such release in a public repository.', 'staticberg' ), $repository );
		}
		$data = 200 === $status ? json_decode( wp_remote_retrieve_body( $response ), true ) : null;
		if ( ! is_array( $data ) ) {
			throw $this->unreachable( $repository );
		}

		return $data;
	}

	/**
	 * Words a request that got no usable answer.
	 *
	 * @param string $repository GitHub repository URL.
	 * @return SourceException Failure with code `github_unreachable`.
	 */
	private function unreachable( string $repository ): SourceException {
		return SourceException::create( 'github_unreachable', __( 'GitHub could not be reached, or allows no more requests for now. Try again later.', 'staticberg' ), $repository );
	}
}
