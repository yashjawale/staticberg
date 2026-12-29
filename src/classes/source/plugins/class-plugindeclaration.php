<?php
/**
 * One plugin declared in `.staticberg/site.json`.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * One validated, pinned plugin source.
 *
 * Two shapes exist, told apart by `source`:
 *
 * - `wordpress.org`: `slug` and an exact `version`.
 * - `github`: `slug`, a GitHub `repository` URL, the tag of a `release`, the name of the ZIP `asset` attached to it,
 *   and the `sha256` of that file.
 *
 * `slug` is the plugin's directory under `wp-content/plugins`, which appears in built asset URLs.
 */
final readonly class PluginDeclaration {
	public const WORDPRESS_ORG = ThemeDeclaration::WORDPRESS_ORG;
	public const GITHUB        = ThemeDeclaration::GITHUB;

	/**
	 * Fields of each source in output order.
	 *
	 * @var array<string, string[]>
	 */
	private const FIELDS = array(
		self::WORDPRESS_ORG => array( 'source', 'slug', 'version' ),
		self::GITHUB        => array( 'source', 'slug', 'repository', 'release', 'asset', 'sha256' ),
	);

	/**
	 * Creates a declaration from values {@see self::from_array()} has validated.
	 *
	 * @param string $source     One of the class constants.
	 * @param string $slug       Plugin directory name.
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
	 * @param array<string, mixed> $data      Decoded entry of the `plugins` list.
	 * @param string               $file_path Source path for diagnostics.
	 * @return self
	 * @throws SourceException With code `invalid_file` when a field is missing, unknown, unpinned, or unsafe.
	 */
	public static function from_array( array $data, string $file_path = SiteSettingsDocument::PATH ): self {
		$source = SourceFields::string( $data, 'source', $file_path, true );
		if ( ! isset( self::FIELDS[ $source ] ) ) {
			throw SourceException::create( 'invalid_file', __( 'A plugin "source" must be "wordpress.org" or "github".', 'staticberg' ), $file_path );
		}
		SourceFields::assert_keys( $data, self::FIELDS[ $source ], $file_path );

		$slug = SourceFields::string( $data, 'slug', $file_path, true );
		// The slug becomes a directory name under wp-content/plugins, so it must not be a path or hidden.
		if ( ! preg_match( '/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,99}$/D', $slug ) || str_ends_with( $slug, '.' ) || 'staticberg' === strtolower( $slug ) ) {
			throw SourceException::create( 'invalid_file', __( 'A plugin "slug" must be a plugin directory name made of letters, numbers, hyphens, underscores, and dots, and not Staticberg itself.', 'staticberg' ), $file_path );
		}

		$version    = '';
		$repository = '';
		$release    = '';
		$asset      = '';
		$sha256     = '';
		if ( self::WORDPRESS_ORG === $source ) {
			$version = SourceFields::string( $data, 'version', $file_path, true );
			if ( ! self::is_version( $version ) ) {
				throw SourceException::create( 'invalid_file', __( 'A plugin "version" must be one exact release, not "latest" or a range, such as "1.5".', 'staticberg' ), $file_path );
			}
		} else {
			$repository = SourceFields::string( $data, 'repository', $file_path, true );
			if ( null === ThemeDeclaration::repository_parts( $repository ) ) {
				throw SourceException::create( 'invalid_file', __( 'A plugin "repository" must be a GitHub URL such as "https://github.com/owner/name".', 'staticberg' ), $file_path );
			}
			$release = SourceFields::string( $data, 'release', $file_path, true );
			if ( ! ThemeDeclaration::is_tag_name( $release ) ) {
				throw SourceException::create( 'invalid_file', __( 'A plugin "release" must be a tag name made of letters, numbers, dots, hyphens, underscores, plus signs, and slashes, such as "v1.2.0".', 'staticberg' ), $file_path );
			}
			$asset = SourceFields::string( $data, 'asset', $file_path, true );
			if ( ! ThemeDeclaration::is_asset_name( $asset ) ) {
				throw SourceException::create( 'invalid_file', __( 'A plugin "asset" must be the name of a ZIP file attached to the release, such as "name.zip".', 'staticberg' ), $file_path );
			}
			$sha256 = SourceFields::string( $data, 'sha256', $file_path, true );
			if ( ! preg_match( '/^[0-9a-f]{64}$/D', $sha256 ) ) {
				throw SourceException::create( 'invalid_file', __( 'A plugin "sha256" must be the 64-character lowercase SHA-256 of the ZIP file.', 'staticberg' ), $file_path );
			}
		}

		return new self( $source, $slug, $version, $repository, $release, $asset, $sha256 );
	}

	/**
	 * Validates the whole `plugins` list.
	 *
	 * @param array<int, array<string, mixed>> $entries   Decoded entries.
	 * @param string                           $file_path Source path for diagnostics.
	 * @return list<self> Declarations in slug order.
	 * @throws SourceException With code `invalid_file` when an entry is invalid or a plugin is declared twice.
	 */
	public static function list_from_array( array $entries, string $file_path = SiteSettingsDocument::PATH ): array {
		$plugins = array();
		foreach ( $entries as $entry ) {
			$plugin = self::from_array( $entry, $file_path );
			// Folded, because case-insensitive file systems would merge the two directories.
			$key = strtolower( $plugin->slug );
			if ( isset( $plugins[ $key ] ) ) {
				throw SourceException::create( 'invalid_file', sprintf( /* translators: %s: plugin slug. */ __( 'The plugin "%s" is declared twice.', 'staticberg' ), $plugin->slug ), $file_path );
			}
			$plugins[ $key ] = $plugin;
		}
		ksort( $plugins, SORT_STRING );

		return array_values( $plugins );
	}

	/**
	 * Tells whether a string names one exact release.
	 *
	 * @param string $version Version.
	 * @return bool False for "latest", "trunk", and ranges such as "^1.0".
	 */
	public static function is_version( string $version ): bool {
		return 1 === preg_match( '/^\d[0-9A-Za-z.+_-]*$/D', $version ) && 1 !== preg_match( '/\.x(\.|$)/i', $version );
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
	 * Gets the URL of the ZIP package that holds the plugin.
	 *
	 * @return string HTTPS URL.
	 */
	public function package_url(): string {
		if ( self::WORDPRESS_ORG === $this->source ) {
			return sprintf( 'https://downloads.wordpress.org/plugin/%s.%s.zip', rawurlencode( $this->slug ), rawurlencode( $this->version ) );
		}
		return ThemeDeclaration::release_url( $this->repository, $this->release, $this->asset );
	}
}
