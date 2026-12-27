<?php
/**
 * The opt-in search setting and the places search takes in a built site.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Tells whether the static site gets search, and names what a build with search adds.
 */
final class SiteSearch {
	/** Option that is set while search is on. */
	public const OPTION = 'staticberg_search';

	/** Output path of the page that shows results. */
	public const ROUTE = 'search/index.html';

	/** Output directory Pagefind writes its index and script to. */
	public const INDEX_DIRECTORY = 'pagefind';

	/** Output directory of Staticberg's own script and style for the results page. */
	public const ASSET_DIRECTORY = 'staticberg-search';

	/** Files published there, copied from the plugin's `src/search/`. */
	public const ASSET_FILES = array( 'search.js', 'search.css' );

	/**
	 * Tells whether search is turned on.
	 *
	 * @return bool True when builds include search.
	 */
	public static function is_enabled(): bool {
		return (bool) get_option( self::OPTION, false );
	}

	/**
	 * Turns search on or off.
	 *
	 * @param bool $enabled Whether builds include search.
	 */
	public static function set_enabled( bool $enabled ): void {
		if ( $enabled ) {
			update_option( self::OPTION, '1', false );
			return;
		}
		delete_option( self::OPTION );
	}

	/**
	 * Names the current script and style, so that a browser does not keep an older copy after a site is updated.
	 *
	 * Taken from the files themselves, so the same files give the same address on every build.
	 *
	 * @return string Short hash of the files' contents.
	 */
	public static function asset_version(): string {
		$hashes = '';
		foreach ( self::ASSET_FILES as $file ) {
			$hashes .= (string) hash_file( 'sha256', dirname( __DIR__, 3 ) . '/search/' . $file );
		}

		return substr( hash( 'sha256', $hashes ), 0, 12 );
	}

	/**
	 * Returns the results page's address on the WordPress site, which URL rewriting maps to the published one.
	 *
	 * @return string URL.
	 */
	public static function url(): string {
		return home_url( '/' . dirname( self::ROUTE ) . '/' );
	}

	/**
	 * Tells whether a route would be written where search writes its own files.
	 *
	 * @param string $path Output path of a route.
	 * @return bool True when the route cannot be exported while search is on.
	 */
	public static function is_reserved( string $path ): bool {
		return self::ROUTE === $path
			|| str_starts_with( $path, self::INDEX_DIRECTORY . '/' )
			|| str_starts_with( $path, self::ASSET_DIRECTORY . '/' );
	}
}
