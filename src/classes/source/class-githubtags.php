<?php
/**
 * Looks up a GitHub repository's tags.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Asks GitHub which tags a theme's or plugin's repository has and which commit a tag points to.
 *
 * Only authoring uses this. Import and build work from the commit and never ask. Requests are anonymous,
 * so GitHub allows 60 an hour from one address.
 */
final class GitHubTags {
	/**
	 * Finds the commit a tag points to.
	 *
	 * @param string $repository GitHub repository URL.
	 * @param string $tag        Tag name.
	 * @return string Full commit SHA; for an annotated tag, the commit it tags.
	 * @throws SourceException With code `invalid_file`, `ref_not_found`, or `github_unreachable`.
	 */
	public function resolve( string $repository, string $tag ): string {
		if ( ! ThemeDeclaration::is_tag_name( $tag ) ) {
			throw SourceException::create( 'invalid_file', __( 'The tag must be a plain name such as "v1.2.0".', 'staticberg' ) );
		}
		// The full ref name means a branch with the same name as the tag cannot be picked instead.
		$path   = 'commits/refs/tags/' . implode( '/', array_map( 'rawurlencode', explode( '/', $tag ) ) );
		$commit = trim( $this->get( $repository, $path, 'application/vnd.github.sha' ) );
		if ( ! preg_match( '/^[0-9a-f]{40}$/D', $commit ) ) {
			throw $this->unreachable( $repository );
		}

		return $commit;
	}

	/**
	 * Lists the names of all of a repository's tags.
	 *
	 * @param string $repository GitHub repository URL.
	 * @return list<string> Tag names.
	 * @throws SourceException With code `invalid_file`, `ref_not_found`, or `github_unreachable`.
	 */
	public function tags( string $repository ): array {
		// Unlike the tags endpoint, this one answers with every tag at once instead of 100 at a time.
		$refs = json_decode( $this->get( $repository, 'git/matching-refs/tags/', 'application/vnd.github+json' ), true );
		if ( ! is_array( $refs ) ) {
			throw $this->unreachable( $repository );
		}
		$tags = array();
		foreach ( $refs as $ref ) {
			$tags[] = substr( (string) ( $ref['ref'] ?? '' ), strlen( 'refs/tags/' ) );
		}

		return $tags;
	}

	/**
	 * Picks the highest version tag above the current one.
	 *
	 * Only plain versions such as `v1.3.0` or `1.3.0` count, which leaves out pre-releases and tags that
	 * name something else, such as one theme of several in a repository.
	 *
	 * @param string   $current Tag in use.
	 * @param string[] $tags    All tags of the repository.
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
	 * Requests something about a repository from GitHub's REST API.
	 *
	 * @param string $repository GitHub repository URL.
	 * @param string $path       Path below the repository, already encoded.
	 * @param string $accept     Media type to ask for.
	 * @return string Response body.
	 * @throws SourceException With code `invalid_file`, `ref_not_found`, or `github_unreachable`.
	 */
	private function get( string $repository, string $path, string $accept ): string {
		$parts = ThemeDeclaration::repository_parts( $repository );
		if ( null === $parts ) {
			throw SourceException::create( 'invalid_file', __( 'The repository must be a GitHub URL such as "https://github.com/owner/name".', 'staticberg' ) );
		}
		$response = wp_remote_get(
			sprintf( 'https://api.github.com/repos/%s/%s/%s', $parts[0], $parts[1], $path ),
			array(
				'headers' => array( 'Accept' => $accept ),
				'timeout' => 15,
			)
		);
		if ( is_wp_error( $response ) ) {
			throw $this->unreachable( $repository );
		}
		$status = wp_remote_retrieve_response_code( $response );
		// GitHub answers 422 for a ref it cannot find, and 404 for a repository that is missing or private.
		if ( 404 === $status || 422 === $status ) {
			throw SourceException::create( 'ref_not_found', __( 'GitHub has no such tag or public repository.', 'staticberg' ), $repository );
		}
		if ( 200 !== $status ) {
			throw $this->unreachable( $repository );
		}

		return wp_remote_retrieve_body( $response );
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
