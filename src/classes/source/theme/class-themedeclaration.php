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
 * - `git`: `slug`, a GitHub `repository` URL, a full `commit` SHA, an optional `subdirectory` holding the theme, and
 *   an optional `ref`, the tag the commit was looked up from. Only `commit` decides which code is used.
 * - `local`: `slug` only; the files are committed with the source under `themes/<slug>/`.
 *
 * `slug` is always the directory the theme is installed into, which appears in built asset URLs.
 */
final readonly class ThemeDeclaration {
	public const WORDPRESS_ORG = 'wordpress.org';
	public const GIT           = 'git';
	public const LOCAL         = 'local';

	/**
	 * Fields of each source in output order.
	 *
	 * @var array<string, string[]>
	 */
	private const FIELDS = array(
		self::WORDPRESS_ORG => array( 'source', 'slug', 'version' ),
		self::GIT           => array( 'source', 'slug', 'repository', 'ref', 'commit', 'subdirectory' ),
		self::LOCAL         => array( 'source', 'slug' ),
	);

	/**
	 * Creates a declaration from values {@see self::from_array()} has validated.
	 *
	 * @param string $source       One of the class constants.
	 * @param string $slug         Theme directory name.
	 * @param string $version      Exact version for WordPress.org, otherwise empty.
	 * @param string $repository   GitHub repository URL for Git, otherwise empty.
	 * @param string $commit       Full commit SHA for Git, otherwise empty.
	 * @param string $subdirectory Theme directory within the repository, or empty for its root.
	 * @param string $ref          Tag the commit came from, or empty when it was given directly.
	 */
	private function __construct(
		public string $source,
		public string $slug,
		public string $version,
		public string $repository,
		public string $commit,
		public string $subdirectory,
		public string $ref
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
			throw SourceException::create( 'invalid_file', __( 'The theme "source" must be "wordpress.org", "git", or "local".', 'staticberg' ), $file_path );
		}
		SourceFields::assert_keys( $data, self::FIELDS[ $source ], $file_path );

		$slug = SourceFields::string( $data, 'slug', $file_path, true );
		// The slug becomes a directory name under wp-content/themes and themes/, so it must not be a path or hidden.
		if ( ! preg_match( '/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,99}$/D', $slug ) || str_ends_with( $slug, '.' ) ) {
			throw SourceException::create( 'invalid_file', __( 'The theme "slug" must be a theme directory name made of letters, numbers, hyphens, underscores, and dots.', 'staticberg' ), $file_path );
		}

		$version      = '';
		$repository   = '';
		$commit       = '';
		$subdirectory = '';
		$ref          = '';
		if ( self::WORDPRESS_ORG === $source ) {
			$version = SourceFields::string( $data, 'version', $file_path, true );
			// A real version starts with a digit, which rules out "latest", "trunk", and ranges such as "^1.0".
			if ( ! preg_match( '/^\d[0-9A-Za-z.+_-]*$/D', $version ) || preg_match( '/\.x(\.|$)/i', $version ) ) {
				throw SourceException::create( 'invalid_file', __( 'The theme "version" must be one exact release, not "latest" or a range. Copy the Version from the theme\'s style.css, such as "1.5".', 'staticberg' ), $file_path );
			}
		}
		if ( self::GIT === $source ) {
			$repository = SourceFields::string( $data, 'repository', $file_path, true );
			if ( null === self::repository_parts( $repository ) ) {
				throw SourceException::create( 'invalid_file', __( 'The theme "repository" must be a GitHub URL such as "https://github.com/owner/name".', 'staticberg' ), $file_path );
			}
			$commit = SourceFields::string( $data, 'commit', $file_path, true );
			if ( ! preg_match( '/^[0-9a-f]{40}$/D', $commit ) ) {
				throw SourceException::create( 'invalid_file', __( 'The theme "commit" must be a full 40-character lowercase commit SHA, not a branch or tag. Find it with "git rev-parse <branch-or-tag>^{commit}".', 'staticberg' ), $file_path );
			}
			$subdirectory = SourceFields::string( $data, 'subdirectory', $file_path );
			if ( '' !== $subdirectory ) {
				SourcePath::assert_safe( $subdirectory );
			}
			$ref = SourceFields::string( $data, 'ref', $file_path );
			if ( '' !== $ref && ! self::is_tag_name( $ref ) ) {
				throw SourceException::create( 'invalid_file', __( 'The theme "ref" must be a tag name made of letters, numbers, dots, hyphens, underscores, plus signs, and slashes, such as "v1.2.0".', 'staticberg' ), $file_path );
			}
		}

		return new self( $source, $slug, $version, $repository, $commit, $subdirectory, $ref );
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
	 * Gets the fields that decide which code is used, which is all of them except the informational tag.
	 *
	 * @return array<string, string> Declaration in its source form without `ref`.
	 */
	public function identity(): array {
		return array_diff_key( $this->to_array(), array( 'ref' => '' ) );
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
		if ( self::GIT === $this->source ) {
			list( $owner, $name ) = self::repository_parts( $this->repository );

			// codeload serves the archive of exactly this commit without the REST API's rate limit.
			return sprintf( 'https://codeload.github.com/%s/%s/zip/%s', $owner, $name, $this->commit );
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
