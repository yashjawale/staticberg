<?php
/**
 * One plugin declared in `.staticberg/site.json`.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

use Staticberg\Traits\PinnedDeclaration;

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
	use PinnedDeclaration;

	/** Directory of wordpress.org that holds the packages. */
	private const DIRECTORY = 'plugin';

	/**
	 * Fields of each source in output order.
	 *
	 * @var array<string, string[]>
	 */
	private const FIELDS = array(
		self::WORDPRESS_ORG => array( 'source', 'slug', 'version' ),
		self::GITHUB        => array( 'source', 'slug', ...GitHubPin::FIELDS ),
	);

	/**
	 * Validates a decoded declaration.
	 *
	 * @param array<string, mixed> $data      Decoded entry of the `plugins` list.
	 * @param string               $file_path Source path for diagnostics.
	 * @return self
	 * @throws SourceException With code `invalid_file` when a field is missing, unknown, unpinned, or unsafe.
	 */
	public static function from_array( array $data, string $file_path = SiteSettingsDocument::PATH ): self {
		return self::validate(
			$data,
			$file_path,
			array(
				'source'  => __( 'A plugin "source" must be "wordpress.org" or "github".', 'staticberg' ),
				'slug'    => __( 'A plugin "slug" must be a plugin directory name made of letters, numbers, hyphens, underscores, and dots, and not Staticberg itself.', 'staticberg' ),
				'version' => __( 'A plugin "version" must be one exact release, not "latest" or a range, such as "1.5".', 'staticberg' ),
			)
		);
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
	 * Tells whether a slug may be declared, which Staticberg itself may not.
	 *
	 * @param string $slug Directory name.
	 * @return bool True for a plain name.
	 */
	private static function is_slug( string $slug ): bool {
		return SourceFields::is_directory_name( $slug ) && 'staticberg' !== strtolower( $slug );
	}
}
