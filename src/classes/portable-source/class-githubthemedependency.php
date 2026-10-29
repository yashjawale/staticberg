<?php
/**
 * Resolves and downloads immutable GitHub theme sources.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

/**
 * Restricts Git-backed theme operations to public repositories hosted on github.com.
 */
final class GitHubThemeDependency {
	/**
	 * Parses a GitHub HTTPS repository URL.
	 *
	 * @param string $repository Repository URL.
	 * @return array{owner: string, repository: string} Canonical repository coordinates.
	 * @throws \InvalidArgumentException When URL is not a supported GitHub repository URL.
	 */
	public function parse_repository( string $repository ): array {
		$parts = parse_url( $repository ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Parse URL syntax without requiring WordPress so repository policy stays unit-testable.
		// Accept exactly owner/repository paths with an optional .git suffix.
		if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || 'github.com' !== strtolower( (string) ( $parts['host'] ?? '' ) ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) || ! preg_match( '#^/([A-Za-z0-9-]+)/([A-Za-z0-9_.-]+?)(?:\.git)?/?$#', (string) ( $parts['path'] ?? '' ), $matches ) ) {
			throw new \InvalidArgumentException( 'Git theme repositories must be HTTPS GitHub URLs in owner/repository form.' );
		}
		return array(
			'owner'      => $matches[1],
			'repository' => preg_replace( '/\.git$/', '', $matches[2] ),
		);
	}

	/**
	 * Resolves a branch, tag, or commit-ish through the GitHub commits API.
	 *
	 * @param string $repository Repository URL.
	 * @param string $ref Git ref.
	 * @return string Full commit SHA.
	 * @throws \InvalidArgumentException When repository/ref is invalid.
	 * @throws \RuntimeException When GitHub cannot resolve the ref.
	 */
	public function resolve_commit( string $repository, string $ref ): string {
		$coordinates = $this->parse_repository( $repository );
		if ( '' === trim( $ref ) || strlen( $ref ) > 200 || str_contains( $ref, "\0" ) ) {
			throw new \InvalidArgumentException( 'The GitHub theme ref is empty or invalid.' );
		}
		$url      = sprintf( 'https://api.github.com/repos/%s/%s/commits/%s', rawurlencode( $coordinates['owner'] ), rawurlencode( $coordinates['repository'] ), implode( '/', array_map( 'rawurlencode', explode( '/', $ref ) ) ) );
		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 20,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'Staticberg-Portable-Source',
				),
			)
		);
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			throw new \RuntimeException( 'GitHub could not resolve the declared theme ref.' );
		}
		// GitHub must return a full 40-character hexadecimal commit object ID.
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || ! is_string( $body['sha'] ?? null ) || ! preg_match( '/^[0-9a-f]{40}$/i', $body['sha'] ) ) {
			throw new \RuntimeException( 'GitHub returned no full commit SHA for the declared theme ref.' );
		}
		return strtolower( $body['sha'] );
	}

	/**
	 * Builds the immutable GitHub archive URL for a full commit SHA.
	 *
	 * @param string $repository Repository URL.
	 * @param string $commit Full commit SHA.
	 * @return string Archive URL.
	 * @throws \InvalidArgumentException When repository or commit is invalid.
	 */
	public function archive_url( string $repository, string $commit ): string {
		$coordinates = $this->parse_repository( $repository );
		// Pin archive URLs to immutable full commit IDs, not branches or tags.
		if ( ! preg_match( '/^[0-9a-f]{40}$/i', $commit ) ) {
			throw new \InvalidArgumentException( 'GitHub theme archives require a full 40-character commit SHA.' );
		}
		return sprintf( 'https://api.github.com/repos/%s/%s/zipball/%s', rawurlencode( $coordinates['owner'] ), rawurlencode( $coordinates['repository'] ), strtolower( $commit ) );
	}
}
