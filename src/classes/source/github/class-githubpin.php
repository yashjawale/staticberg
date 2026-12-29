<?php
/**
 * The GitHub release half of a theme or plugin declaration.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Rules for the fields that pin a ZIP file attached to a GitHub release, shared by themes and plugins.
 */
final class GitHubPin {
	/** The pin's fields, in output order. */
	public const FIELDS = array( 'repository', 'release', 'asset', 'sha256' );

	/**
	 * Validates the pin of a decoded declaration.
	 *
	 * @param array<string, mixed> $data      Decoded declaration.
	 * @param string               $file_path Source path for diagnostics.
	 * @return array{repository: string, release: string, asset: string, sha256: string}
	 * @throws SourceException With code `invalid_file` when a field is missing or unsafe.
	 */
	public static function validate( array $data, string $file_path ): array {
		$repository = SourceFields::string( $data, 'repository', $file_path, true );
		if ( null === self::repository_parts( $repository ) ) {
			throw SourceException::create( 'invalid_file', __( 'A theme or plugin "repository" must be a GitHub URL such as "https://github.com/owner/name".', 'staticberg' ), $file_path );
		}
		$release = SourceFields::string( $data, 'release', $file_path, true );
		if ( ! self::is_tag_name( $release ) ) {
			throw SourceException::create( 'invalid_file', __( 'A theme or plugin "release" must be a tag name made of letters, numbers, dots, hyphens, underscores, plus signs, and slashes, such as "v1.2.0".', 'staticberg' ), $file_path );
		}
		$asset = SourceFields::string( $data, 'asset', $file_path, true );
		if ( ! self::is_asset_name( $asset ) ) {
			throw SourceException::create( 'invalid_file', __( 'A theme or plugin "asset" must be the name of a ZIP file attached to the release, such as "name.zip".', 'staticberg' ), $file_path );
		}
		$sha256 = SourceFields::string( $data, 'sha256', $file_path, true );
		if ( ! preg_match( '/^[0-9a-f]{64}$/D', $sha256 ) ) {
			throw SourceException::create( 'invalid_file', __( 'A theme or plugin "sha256" must be the 64-character lowercase SHA-256 of the ZIP file.', 'staticberg' ), $file_path );
		}

		return compact( 'repository', 'release', 'asset', 'sha256' );
	}

	/**
	 * Tells whether a tag name is one Staticberg accepts.
	 *
	 * Git allows more, including characters a shell would run if the name were pasted into a command.
	 *
	 * @param string $name Tag name.
	 * @return bool True for a plain name.
	 */
	public static function is_tag_name( string $name ): bool {
		return 1 === preg_match( '#^[A-Za-z0-9_][A-Za-z0-9_.+/-]{0,99}$#D', $name ) && ! str_contains( $name, '..' );
	}

	/**
	 * Tells whether a name is one a release's ZIP file may have.
	 *
	 * GitHub keeps asset names to these characters, so anything else was not copied from a release.
	 *
	 * @param string $name File name.
	 * @return bool True for a plain ZIP file name.
	 */
	public static function is_asset_name( string $name ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_][A-Za-z0-9_.+-]{0,199}\.zip$/Di', $name );
	}

	/**
	 * Gets the address a release's ZIP file is downloaded from, which needs no API request.
	 *
	 * @param string $repository GitHub repository URL, already validated.
	 * @param string $release    Tag of the release.
	 * @param string $asset      Name of the file.
	 * @return string HTTPS URL.
	 */
	public static function url( string $repository, string $release, string $asset ): string {
		list( $owner, $name ) = self::repository_parts( $repository );

		return sprintf( 'https://github.com/%s/%s/releases/download/%s/%s', $owner, $name, implode( '/', array_map( 'rawurlencode', explode( '/', $release ) ) ), rawurlencode( $asset ) );
	}

	/**
	 * Splits a GitHub repository URL.
	 *
	 * @param string $repository Repository URL, optionally ending in `.git`.
	 * @return array{0: string, 1: string}|null Owner and repository name, or null when the URL is not a plain GitHub repository.
	 */
	public static function repository_parts( string $repository ): ?array {
		// Anchored to github.com over HTTPS with no credentials, port, query, or extra path segments.
		if ( ! preg_match( '#^https://github\.com/([A-Za-z0-9-]+)/([A-Za-z0-9_.-]+?)(?:\.git)?$#D', $repository, $match ) || in_array( $match[2], array( '.', '..' ), true ) ) {
			return null;
		}

		return array( $match[1], $match[2] );
	}
}
