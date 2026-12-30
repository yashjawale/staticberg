<?php
/**
 * The theme declared in `.staticberg/site.json`.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

use Staticberg\Traits\PinnedDeclaration;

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
	use PinnedDeclaration;

	public const LOCAL = 'local';

	/** Directory of wordpress.org that holds the packages. */
	private const DIRECTORY = 'theme';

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
	 * Validates a decoded declaration.
	 *
	 * @param array<string, mixed> $data      Decoded `theme` mapping.
	 * @param string               $file_path Source path for diagnostics.
	 * @return self
	 * @throws SourceException With code `invalid_file` when a field is missing, unknown, unpinned, or unsafe.
	 */
	public static function from_array( array $data, string $file_path = SiteSettingsDocument::PATH ): self {
		return self::validate(
			$data,
			$file_path,
			array(
				'source'  => __( 'The theme "source" must be "wordpress.org", "github", or "local".', 'staticberg' ),
				'slug'    => __( 'The theme "slug" must be a theme directory name made of letters, numbers, hyphens, underscores, and dots.', 'staticberg' ),
				'version' => __( 'The theme "version" must be one exact release, not "latest" or a range. Copy the Version from the theme\'s style.css, such as "1.5".', 'staticberg' ),
			)
		);
	}
}
