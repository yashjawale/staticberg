<?php
/**
 * What a theme declaration and a plugin declaration have in common.
 *
 * @package Staticberg\Traits
 */

namespace Staticberg\Traits;

use Staticberg\Source\GitHubPin;
use Staticberg\Source\SourceException;
use Staticberg\Source\SourceFields;

/**
 * Validates, serializes, and locates one pinned theme or plugin.
 *
 * The using class lists the fields of each source it accepts in `FIELDS`, in output order, and names its
 * wordpress.org directory in `DIRECTORY`.
 */
trait PinnedDeclaration {
	public const WORDPRESS_ORG = 'wordpress.org'; // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- The source format's literal identifier, not prose.
	public const GITHUB        = 'github';

	/**
	 * Creates a declaration from values {@see self::from_array()} has validated.
	 *
	 * @param string $source     One of the class constants.
	 * @param string $slug       Directory name.
	 * @param string $version    Exact version for WordPress.org, otherwise empty.
	 * @param string $repository GitHub repository URL for GitHub, otherwise empty.
	 * @param string $release    Tag of the GitHub release, otherwise empty.
	 * @param string $asset      Name of the release's ZIP file, otherwise empty.
	 * @param string $sha256     SHA-256 of that file, otherwise empty.
	 */
	private function __construct(
		public readonly string $source,
		public readonly string $slug,
		public readonly string $version,
		public readonly string $repository,
		public readonly string $release,
		public readonly string $asset,
		public readonly string $sha256
	) {}

	/**
	 * Validates a decoded declaration.
	 *
	 * @param array<string, mixed>                                 $data      Decoded declaration.
	 * @param string                                               $file_path Source path for diagnostics.
	 * @param array{source: string, slug: string, version: string} $messages  Translated message for each field that can be wrong.
	 * @return self
	 * @throws SourceException With code `invalid_file` when a field is missing, unknown, unpinned, or unsafe.
	 */
	private static function validate( array $data, string $file_path, array $messages ): self {
		$source = SourceFields::string( $data, 'source', $file_path, true );
		if ( ! isset( self::FIELDS[ $source ] ) ) {
			throw SourceException::create( 'invalid_file', $messages['source'], $file_path ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text diagnostic, escaped where it is shown.
		}
		SourceFields::assert_keys( $data, self::FIELDS[ $source ], $file_path );

		$slug = SourceFields::string( $data, 'slug', $file_path, true );
		if ( ! self::is_slug( $slug ) ) {
			throw SourceException::create( 'invalid_file', $messages['slug'], $file_path ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text diagnostic, escaped where it is shown.
		}

		$version = '';
		$pin     = array_fill_keys( GitHubPin::FIELDS, '' );
		if ( self::WORDPRESS_ORG === $source ) {
			$version = SourceFields::string( $data, 'version', $file_path, true );
			if ( ! self::is_version( $version ) ) {
				throw SourceException::create( 'invalid_file', $messages['version'], $file_path ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text diagnostic, escaped where it is shown.
			}
		}
		if ( self::GITHUB === $source ) {
			$pin = GitHubPin::validate( $data, $file_path );
		}

		return new self( $source, $slug, $version, $pin['repository'], $pin['release'], $pin['asset'], $pin['sha256'] );
	}

	/**
	 * Tells whether a slug may be declared. It becomes a directory name, so it must not be a path or hidden.
	 *
	 * @param string $slug Directory name.
	 * @return bool True for a plain name.
	 */
	private static function is_slug( string $slug ): bool {
		return SourceFields::is_directory_name( $slug );
	}

	/**
	 * Tells whether a string names one exact release.
	 *
	 * @param string $version Version.
	 * @return bool False for "latest", "trunk", and ranges such as "^1.0".
	 */
	public static function is_version( string $version ): bool {
		// A real version starts with a digit.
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
	 * Gets the URL of the ZIP package that holds the theme or plugin.
	 *
	 * @return string HTTPS URL, or an empty string for local files, which are not downloaded.
	 */
	public function package_url(): string {
		return match ( $this->source ) {
			self::WORDPRESS_ORG => sprintf( 'https://downloads.wordpress.org/%s/%s.%s.zip', self::DIRECTORY, rawurlencode( $this->slug ), rawurlencode( $this->version ) ),
			self::GITHUB        => GitHubPin::url( $this->repository, $this->release, $this->asset ),
			default             => '',
		};
	}
}
