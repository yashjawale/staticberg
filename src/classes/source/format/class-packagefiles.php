<?php
/**
 * Rules for the files of a theme or plugin directory.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Decides which files of a theme or plugin belong in source or an installed copy, and whether a file set is a supported theme.
 */
final class PackageFiles {
	/**
	 * Tells whether a relative path belongs to the theme or plugin rather than development or private data.
	 *
	 * Hidden entries (`.git`, `.env`, `.DS_Store`) can hold secrets or local state, and `node_modules` is
	 * development tooling, so neither is exported, installed, or compared.
	 *
	 * @param string $relative Slash-separated path within the directory.
	 * @return bool Whether the file is part of the theme or plugin.
	 */
	public static function is_included( string $relative ): bool {
		foreach ( explode( '/', $relative ) as $segment ) {
			if ( str_starts_with( $segment, '.' ) || 'node_modules' === $segment ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Tells whether a directory holds nothing that source leaves out, such as a Git checkout.
	 *
	 * @param string $directory Theme or plugin directory.
	 * @return bool False when there is such a file, which replacing the directory would delete for good.
	 * @throws SourceException With code `invalid_path` when an included entry is a symlink or special file.
	 */
	public static function holds_only_included( string $directory ): bool {
		$skipped = false;
		SourceFilesystem::list_files(
			$directory,
			static function ( string $relative ) use ( &$skipped ): bool {
				$included = self::is_included( $relative );
				$skipped  = $skipped || ! $included;

				return $included;
			}
		);

		return ! $skipped;
	}

	/**
	 * Lists the files of a theme or plugin directory.
	 *
	 * @param string $directory Theme or plugin directory.
	 * @return array<string, string> Relative path => absolute path, sorted; empty when the directory does not exist.
	 * @throws SourceException With code `invalid_path` when an included entry is a symlink or special file.
	 */
	public static function list( string $directory ): array {
		return SourceFilesystem::list_files( $directory, self::is_included( ... ) );
	}

	/**
	 * Fingerprints a directory, so two copies can be compared.
	 *
	 * @param string $directory Theme or plugin directory.
	 * @return array<string, string> Relative path => SHA-256 digest.
	 * @throws SourceException When a file cannot be listed or read.
	 */
	public static function hashes( string $directory ): array {
		return self::digests( self::list( $directory ) );
	}

	/**
	 * Fingerprints an already listed file set.
	 *
	 * @param array<string, string> $files Relative path => absolute path.
	 * @return array<string, string> Relative path => SHA-256 digest.
	 * @throws SourceException With code `io_error` when a file cannot be read.
	 */
	public static function digests( array $files ): array {
		return array_map( static fn( string $file ): string => hash( 'sha256', SourceFilesystem::read_file( $file ) ), $files );
	}

	/**
	 * Requires a file set to be a standalone block theme.
	 *
	 * @param array<string, string> $files     Relative path => absolute path, from {@see self::list()}.
	 * @param string                $file_path Where the theme came from, for diagnostics.
	 * @throws SourceException With code `invalid_file` for an incomplete theme, or `unsupported_feature` for classic and child themes.
	 */
	public static function assert_block_theme( array $files, string $file_path ): void {
		if ( ! isset( $files['style.css'] ) || '' === self::header( SourceFilesystem::read_file( $files['style.css'] ), 'Theme Name' ) ) {
			throw SourceException::create( 'invalid_file', __( 'This is not a theme: it needs a style.css with a "Theme Name" header.', 'staticberg' ), $file_path );
		}
		if ( ! isset( $files['templates/index.html'] ) ) {
			throw SourceException::create( 'unsupported_feature', __( 'Only block themes are supported, and this theme has no templates/index.html.', 'staticberg' ), $file_path );
		}
		// A child theme also needs its parent pinned, which the single theme declaration cannot express.
		if ( '' !== self::header( SourceFilesystem::read_file( $files['style.css'] ), 'Template' ) ) {
			throw SourceException::create( 'unsupported_feature', __( 'Child themes are not supported yet.', 'staticberg' ), $file_path );
		}
	}

	/**
	 * Reads one `style.css` or plugin file header the way WordPress does, without needing WordPress.
	 *
	 * @param string $css  Contents of the file.
	 * @param string $name Header name such as `Version`.
	 * @return string Header value, or an empty string when absent.
	 */
	public static function header( string $css, string $name ): string {
		// WordPress only reads the first 8 KB, and allows comment punctuation before the header name.
		$css = str_replace( "\r", "\n", substr( $css, 0, 8192 ) );
		if ( ! preg_match( '/^(?:[ \t]*<\?php)?[ \t\/*#@]*' . preg_quote( $name, '/' ) . ':(.*)$/mi', $css, $match ) ) {
			return '';
		}

		return trim( (string) preg_replace( '/\s*(?:\*\/|\?>).*/', '', $match[1] ) );
	}
}
