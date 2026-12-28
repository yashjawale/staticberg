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
 * - `git`: `slug`, a GitHub `repository` URL, a full `commit` SHA, an optional `subdirectory` holding the plugin,
 *   and an optional `ref`, the tag the commit was looked up from. Only `commit` decides which code is used.
 *
 * `slug` is the plugin's directory under `wp-content/plugins`, which appears in built asset URLs.
 */
final readonly class PluginDeclaration {
	public const WORDPRESS_ORG = ThemeDeclaration::WORDPRESS_ORG;
	public const GIT           = ThemeDeclaration::GIT;

	/**
	 * Fields of each source in output order.
	 *
	 * @var array<string, string[]>
	 */
	private const FIELDS = array(
		self::WORDPRESS_ORG => array( 'source', 'slug', 'version' ),
		self::GIT           => array( 'source', 'slug', 'repository', 'ref', 'commit', 'subdirectory' ),
	);

	/**
	 * Creates a declaration from values {@see self::from_array()} has validated.
	 *
	 * @param string $source       One of the class constants.
	 * @param string $slug         Plugin directory name.
	 * @param string $version      Exact version for WordPress.org, otherwise empty.
	 * @param string $repository   GitHub repository URL for Git, otherwise empty.
	 * @param string $commit       Full commit SHA for Git, otherwise empty.
	 * @param string $subdirectory Plugin directory within the repository, or empty for its root.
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
	 * @param array<string, mixed> $data      Decoded entry of the `plugins` list.
	 * @param string               $file_path Source path for diagnostics.
	 * @return self
	 * @throws SourceException With code `invalid_file` when a field is missing, unknown, unpinned, or unsafe.
	 */
	public static function from_array( array $data, string $file_path = SiteSettingsDocument::PATH ): self {
		$source = SourceFields::string( $data, 'source', $file_path, true );
		if ( ! isset( self::FIELDS[ $source ] ) ) {
			throw SourceException::create( 'invalid_file', __( 'A plugin "source" must be "wordpress.org" or "git".', 'staticberg' ), $file_path );
		}
		SourceFields::assert_keys( $data, self::FIELDS[ $source ], $file_path );

		$slug = SourceFields::string( $data, 'slug', $file_path, true );
		// The slug becomes a directory name under wp-content/plugins, so it must not be a path or hidden.
		if ( ! preg_match( '/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,99}$/D', $slug ) || str_ends_with( $slug, '.' ) || 'staticberg' === strtolower( $slug ) ) {
			throw SourceException::create( 'invalid_file', __( 'A plugin "slug" must be a plugin directory name made of letters, numbers, hyphens, underscores, and dots, and not Staticberg itself.', 'staticberg' ), $file_path );
		}

		$version      = '';
		$repository   = '';
		$commit       = '';
		$subdirectory = '';
		$ref          = '';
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
			$commit = SourceFields::string( $data, 'commit', $file_path, true );
			if ( ! preg_match( '/^[0-9a-f]{40}$/D', $commit ) ) {
				throw SourceException::create( 'invalid_file', __( 'A plugin "commit" must be a full 40-character lowercase commit SHA, not a branch or tag.', 'staticberg' ), $file_path );
			}
			$subdirectory = SourceFields::string( $data, 'subdirectory', $file_path );
			if ( '' !== $subdirectory ) {
				SourcePath::assert_safe( $subdirectory );
			}
			$ref = SourceFields::string( $data, 'ref', $file_path );
			if ( '' !== $ref && ! ThemeDeclaration::is_tag_name( $ref ) ) {
				throw SourceException::create( 'invalid_file', __( 'A plugin "ref" must be a tag name made of letters, numbers, dots, hyphens, underscores, plus signs, and slashes, such as "v1.2.0".', 'staticberg' ), $file_path );
			}
		}

		return new self( $source, $slug, $version, $repository, $commit, $subdirectory, $ref );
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
		list( $owner, $name ) = ThemeDeclaration::repository_parts( $this->repository );

		return sprintf( 'https://codeload.github.com/%s/%s/zip/%s', $owner, $name, $this->commit );
	}
}
