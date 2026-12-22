<?php
/**
 * The `docs` configuration of `.staticberg/site.json`.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Validates the ordered list of Markdown documentation sections.
 */
final class DocsSections {
	/**
	 * Names a section directory cannot use: folders the source format owns, and paths WordPress serves itself.
	 *
	 * @var string[]
	 */
	private const RESERVED = array( 'content', 'public', 'themes', 'wp-admin', 'wp-content', 'wp-includes', 'wp-json', 'feed', 'embed', 'page', 'comments', 'search', 'author', 'attachment' );

	/**
	 * Parses the `docs` mapping.
	 *
	 * @param array<string, mixed> $docs      The `docs` mapping, empty when source has none.
	 * @param string               $file_path Source path for diagnostics.
	 * @return list<array{title: string, directory: string}> Sections in navigation order; empty when source has none.
	 * @throws SourceException With code `invalid_file` when the configuration is invalid.
	 */
	public static function parse( array $docs, string $file_path ): array {
		if ( array() === $docs ) {
			return array();
		}

		SourceFields::assert_keys( $docs, array( 'sections' ), $file_path );
		$sections = array();
		foreach ( SourceFields::entries( $docs, 'sections', $file_path ) as $entry ) {
			SourceFields::assert_keys( $entry, array( 'title', 'directory' ), $file_path );
			$title     = SourceFields::string( $entry, 'title', $file_path, true );
			$directory = SourceFields::string( $entry, 'directory', $file_path, true );
			if ( ! self::is_slug( $directory ) || in_array( $directory, self::RESERVED, true ) ) {
				throw SourceException::create(
					'invalid_file',
					sprintf(
						/* translators: %s: directory name. */
						__( 'The section directory "%s" must be a single folder name of lowercase letters, numbers, hyphens, and underscores, and cannot be a reserved name.', 'staticberg' ),
						$directory
					),
					$file_path
				);
			}
			if ( isset( $sections[ $directory ] ) ) {
				throw SourceException::create( 'invalid_file', sprintf( /* translators: %s: directory name. */ __( 'The section directory "%s" is listed twice.', 'staticberg' ), $directory ), $file_path );
			}
			$sections[ $directory ] = array(
				'title'     => $title,
				'directory' => $directory,
			);
		}
		if ( array() === $sections ) {
			throw SourceException::create( 'invalid_file', __( 'The "docs" object must list at least one section.', 'staticberg' ), $file_path );
		}

		return array_values( $sections );
	}

	/**
	 * Tells whether a file or folder name can be used as a page slug without WordPress changing it.
	 *
	 * @param string $name Name without its extension.
	 * @return bool True for lowercase letters, caseless letters, marks, digits, hyphens, and underscores.
	 */
	public static function is_slug( string $name ): bool {
		return 1 === preg_match( '/\A[\p{Ll}\p{Lo}\p{Lm}\p{M}\p{Nd}_-]+\z/u', $name ) && strlen( $name ) <= SourcePath::MAX_SEGMENT_BYTES;
	}
}
