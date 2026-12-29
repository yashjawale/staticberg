<?php
/**
 * The private directory for files that only administrators may download.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Source\SourceException;
use Staticberg\Source\SourceFilesystem;

/**
 * Creates and removes the directory that {@see BuildStore} and {@see SourceStore} keep their files in.
 *
 * The directory is inside uploads, the one place a plugin can count on writing to. Its name carries a random
 * token and it refuses web requests, so its files are only reachable through the checked download endpoints.
 */
final class PrivateDirectory {
	/** Option holding the random part of the directory name. */
	private const TOKEN_OPTION = 'staticberg_build_token';

	/**
	 * Returns the private directory, creating it when needed.
	 *
	 * @return string Absolute path without a trailing slash.
	 * @throws RenderException With `temporary_directory` when it cannot be created.
	 */
	public static function path(): string {
		$token = (string) get_option( self::TOKEN_OPTION, '' );
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
			$token = bin2hex( random_bytes( 16 ) );
			update_option( self::TOKEN_OPTION, $token, false );
		}
		$directory = trailingslashit( wp_upload_dir( null, false )['basedir'] ) . 'staticberg-private-' . $token;
		if ( ! is_file( $directory . '/.htaccess' ) ) {
			try {
				// Apache honors the deny rule; other servers rely on the unguessable name and the empty index.
				SourceFilesystem::write_file( $directory . '/.htaccess', "Require all denied\n" );
				SourceFilesystem::write_file( $directory . '/index.php', "<?php\n// Silence is golden.\n" );
			} catch ( SourceException $exception ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Chained cause; the admin never renders exception text.
				throw new RenderException( 'temporary_directory', 'The private build directory could not be created.', $exception );
			}
		}

		return $directory;
	}

	/**
	 * Removes the directory with everything in it, and forgets its name.
	 */
	public static function remove(): void {
		if ( '' !== (string) get_option( self::TOKEN_OPTION, '' ) ) {
			SourceFilesystem::remove_tree( self::path() );
		}
		delete_option( self::TOKEN_OPTION );
	}

	/**
	 * Reads a JSON file kept in the directory.
	 *
	 * @param string $path Absolute path.
	 * @return array<mixed>|null Decoded data, or null when the file is missing or damaged.
	 */
	public static function read_json( string $path ): ?array {
		$data = is_file( $path ) ? json_decode( SourceFilesystem::read_file( $path ), true ) : null;

		return is_array( $data ) ? $data : null;
	}

	/**
	 * Rejects an ID that could name a path outside the build directory.
	 *
	 * @param string $id Build or upload ID.
	 * @return string The same ID.
	 * @throws RenderException With `invalid_output_path`.
	 */
	public static function safe_id( string $id ): string {
		if ( ! preg_match( '/^[a-f0-9]+$/', $id ) ) {
			throw new RenderException( 'invalid_output_path', 'The build ID is invalid.' );
		}

		return $id;
	}
}
