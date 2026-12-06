<?php
/**
 * Rules for paths inside a portable source tree.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Validates relative source paths so they are safe and portable on every filesystem.
 */
final class SourcePath {
	/**
	 * Longest path segment, in bytes, that source files may use.
	 *
	 * @var int
	 */
	public const MAX_SEGMENT_BYTES = 200;

	/**
	 * Rejects a relative, slash-separated path that could escape its root or fail on another OS.
	 *
	 * @param string $path Relative path such as `content/pages/docs/install.html`.
	 * @throws SourceException With code `invalid_path` when the path is unsafe or not portable.
	 */
	public static function assert_safe( string $path ): void {
		if ( '' === $path || ! mb_check_encoding( $path, 'UTF-8' ) ) {
			throw SourceException::create( 'invalid_path', __( 'The path is empty or is not valid UTF-8.', 'staticberg' ), $path );
		}

		foreach ( explode( '/', $path ) as $segment ) {
			// Empty and dot segments cover absolute paths, doubled slashes, and traversal.
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				throw SourceException::create( 'invalid_path', __( 'The path contains an empty or relative segment.', 'staticberg' ), $path );
			}
			// Reserved characters (including the backslash) and control bytes are unsafe on at least one OS.
			if ( preg_match( '/[<>:"\\\\|?*\x00-\x1f\x7f]/', $segment ) ) {
				throw SourceException::create( 'invalid_path', __( 'The path contains a reserved or control character.', 'staticberg' ), $path );
			}
			// Windows silently drops trailing dots and spaces, which would alias different names.
			if ( str_ends_with( $segment, '.' ) || str_ends_with( $segment, ' ' ) ) {
				throw SourceException::create( 'invalid_path', __( 'A path segment cannot end with a dot or a space.', 'staticberg' ), $path );
			}
			if ( strlen( $segment ) > self::MAX_SEGMENT_BYTES ) {
				throw SourceException::create(
					'invalid_path',
					sprintf(
						/* translators: %d: maximum number of bytes. */
						__( 'A path segment is longer than %d bytes.', 'staticberg' ),
						self::MAX_SEGMENT_BYTES
					),
					$path
				);
			}
		}
	}
}
