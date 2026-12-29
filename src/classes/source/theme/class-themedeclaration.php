<?php
/**
 * The theme declared in `.staticberg/site.json`.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * One validated, pinned theme source.
 *
 * Three shapes exist, told apart by `source`:
 *
 * - `wordpress.org`: `slug` and an exact `version`.
 * - `github`: `slug`, a GitHub `repository` URL, the tag of a `release`, the name of the ZIP `asset` attached to it,
 *   and the `sha256` of that file, so that a file replaced under the same name is refused.
 * - `local`: `slug` only; the files are committed with the source under `themes/<slug>/`.
 *
 * `slug` is always the directory the theme is installed into, which appears in built asset URLs.
 */
final readonly class ThemeDeclaration {
	public const WORDPRESS_ORG = 'wordpress.org';
	public const GITHUB        = 'github';
	public const LOCAL         = 'local';

	/**
	 * Fields of each source in output order.
	 *
	 * @var array<string, string[]>
	 */
	private const FIELDS = array(
		self::WORDPRESS_ORG => array( 'source', 'slug', 'version' ),
		self::GITHUB        => array( 'source', 'slug', 'repository', 'release', 'asset', 'sha256' ),
		self::LOCAL         => array( 'source', 'slug' ),
	);

	/**
	 * Creates a declaration from values {@see self::from_array()} has validated.
	 *
	 * @param string $source     One of the class constants.
	 * @param string $slug       Theme directory name.
	 * @param string $version    Exact version for WordPress.org, otherwise empty.
	 * @param string $repository GitHub repository URL for GitHub, otherwise empty.
	 * @param string $release    Tag of the GitHub release, otherwise empty.
	 * @param string $asset      Name of the release's ZIP file, otherwise empty.
	 * @param string $sha256     SHA-256 of that file, otherwise empty.
	 */
	private function __construct(
		public string $source,
		public string $slug,
		public string $version,
		public string $repository,
		public string $release,
		public string $asset,
		public string $sha256
	) {}

	/**
	 * Validates a decoded declaration.
	 *
	 * @param array<string, mixed> $data      Decoded `theme` mapping.
	 * @param string               $file_path Source path for diagnostics.
	 * @return self
	 * @throws SourceException With code `invalid_file` when a field is missing, unknown, unpinned, or unsafe.
	 */
	public static function from_array( array $data, string $file_path = SiteSettingsDocument::PATH ): self {
		$source = SourceFields::string( $data, 'source', $file_path, true );
		if ( ! isset( self::FIELDS[ $source ] ) ) {
			throw SourceException::create( 'invalid_file', __( 'The theme "source" must be "wordpress.org", "github", or "local".', 'staticberg' ), $file_path );
		}
		SourceFields::assert_keys( $data, self::FIELDS[ $source ], $file_path );

		$slug = SourceFields::string( $data, 'slug', $file_path, true );
		// The slug becomes a directory name under wp-content/themes and themes/, so it must not be a path or hidden.
		if ( ! preg_match( '/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,99}$/D', $slug ) || str_ends_with( $slug, '.' ) ) {
			throw SourceException::create( 'invalid_file', __( 'The theme "slug" must be a theme directory name made of letters, numbers, hyphens, underscores, and dots.', 'staticberg' ), $file_path );
		}

		$version    = '';
		$repository = '';
		$release    = '';
		$asset      = '';
		$sha256     = '';
		if ( self::WORDPRESS_ORG === $source ) {
			$version = SourceFields::string( $data, 'version', $file_path, true );
			// A real version starts with a digit, which rules out "latest", "trunk", and ranges such as "^1.0".
			if ( ! preg_match( '/^\d[0-9A-Za-z.+_-]*$/D', $version ) || preg_match( '/\.x(\.|$)/i', $version ) ) {
				throw SourceException::create( 'invalid_file', __( 'The theme "version" must be one exact release, not "latest" or a range. Copy the Version from the theme\'s style.css, such as "1.5".', 'staticberg' ), $file_path );
			}
		}
		if ( self::GITHUB === $source ) {
			$repository = SourceFields::string( $data, 'repository', $file_path, true );
			if ( null === self::repository_parts( $repository ) ) {
				throw SourceException::create( 'invalid_file', __( 'The theme "repository" must be a GitHub URL such as "https://github.com/owner/name".', 'staticberg' ), $file_path );
			}
			$release = SourceFields::string( $data, 'release', $file_path, true );
			if ( ! self::is_tag_name( $release ) ) {
				throw SourceException::create( 'invalid_file', __( 'The theme "release" must be a tag name made of letters, numbers, dots, hyphens, underscores, plus signs, and slashes, such as "v1.2.0".', 'staticberg' ), $file_path );
			}
			$asset = SourceFields::string( $data, 'asset', $file_path, true );
			if ( ! self::is_asset_name( $asset ) ) {
				throw SourceException::create( 'invalid_file', __( 'The theme "asset" must be the name of a ZIP file attached to the release, such as "name.zip".', 'staticberg' ), $file_path );
			}
			$sha256 = SourceFields::string( $data, 'sha256', $file_path, true );
			if ( ! preg_match( '/^[0-9a-f]{64}$/D', $sha256 ) ) {
				throw SourceException::create( 'invalid_file', __( 'The theme "sha256" must be the 64-character lowercase SHA-256 of the ZIP file.', 'staticberg' ), $file_path );
			}
		}

		return new self( $source, $slug, $version, $repository, $release, $asset, $sha256 );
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
	public static function release_url( string $repository, string $release, string $asset ): string {
		list( $owner, $name ) = self::repository_parts( $repository );

		return sprintf( 'https://github.com/%s/%s/releases/download/%s/%s', $owner, $name, implode( '/', array_map( 'rawurlencode', explode( '/', $release ) ) ), rawurlencode( $asset ) );
	}

	/**
	 * Converts the declaration back to its source form.
	 *
	 * @return array<string, string> Only the fields of this source, in output order.
	 */
	public function to_array(): array {
		$data = array();
		foreach ( self::FIELDS[ $this->source ] as $field ) {
			if ( '' !== $this->$field ) {
				$data[ $field ] = $this->$field;
			}
		}

		return $data;
	}

	/**
	 * Gets the URL of the ZIP package that holds a remote theme.
	 *
	 * @return string HTTPS URL, or an empty string for a local theme, which is not downloaded.
	 */
	public function package_url(): string {
		if ( self::WORDPRESS_ORG === $this->source ) {
			return sprintf( 'https://downloads.wordpress.org/theme/%s.%s.zip', rawurlencode( $this->slug ), rawurlencode( $this->version ) );
		}
		if ( self::GITHUB === $this->source ) {
			return self::release_url( $this->repository, $this->release, $this->asset );
		}

		return '';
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
