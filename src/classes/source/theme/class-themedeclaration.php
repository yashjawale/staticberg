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
		self::GITHUB        => array( 'source', 'slug', ...GitHubPin::FIELDS ),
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
		if ( ! SourceFields::is_directory_name( $slug ) ) {
			throw SourceException::create( 'invalid_file', __( 'The theme "slug" must be a theme directory name made of letters, numbers, hyphens, underscores, and dots.', 'staticberg' ), $file_path );
		}

		$version = '';
		$pin     = array_fill_keys( GitHubPin::FIELDS, '' );
		if ( self::WORDPRESS_ORG === $source ) {
			$version = SourceFields::string( $data, 'version', $file_path, true );
			// A real version starts with a digit, which rules out "latest", "trunk", and ranges such as "^1.0".
			if ( ! preg_match( '/^\d[0-9A-Za-z.+_-]*$/D', $version ) || preg_match( '/\.x(\.|$)/i', $version ) ) {
				throw SourceException::create( 'invalid_file', __( 'The theme "version" must be one exact release, not "latest" or a range. Copy the Version from the theme\'s style.css, such as "1.5".', 'staticberg' ), $file_path );
			}
		}
		if ( self::GITHUB === $source ) {
			$pin = GitHubPin::validate( $data, $file_path );
		}

		return new self( $source, $slug, $version, $pin['repository'], $pin['release'], $pin['asset'], $pin['sha256'] );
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
			return GitHubPin::url( $this->repository, $this->release, $this->asset );
		}

		return '';
	}
}
