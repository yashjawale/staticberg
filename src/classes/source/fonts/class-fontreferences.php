<?php
/**
 * Converts Font Library file references between WordPress and portable source.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Replaces URLs of files in WordPress's fonts directory with portable font paths, and back.
 *
 * The Font Library keeps its files in `wp-content/uploads/fonts/`. A portable reference is the file's
 * path under `public/design/fonts/`, so `src: "https://site/wp-content/uploads/fonts/inter.woff2"`
 * becomes `src: "public/design/fonts/inter.woff2"`. Like {@see MediaReferences}, only quoted or
 * parenthesized values are rewritten and the edit is a text substitution.
 *
 * Fonts live inside the uploads directory, so convert them before media: the media pattern would
 * otherwise take a font file for an upload that has no attachment.
 */
final class FontReferences {
	/**
	 * Source directory that holds font files, and the prefix of every portable font path.
	 *
	 * @var string
	 */
	public const PREFIX = 'public/design/fonts/';

	/**
	 * Characters a font path may contain inside a URL value; it stops at quotes, parentheses, whitespace, queries, and fragments.
	 *
	 * @var string
	 */
	private const PATH_CHARACTERS = '[^"\'()\s<>\\\\?\#]+';

	/**
	 * Finds font file URLs and returns each file's path relative to the fonts directory.
	 *
	 * @param string $text      Block markup or JSON.
	 * @param string $fonts_url Base URL of the fonts directory, such as `https://site/wp-content/uploads/fonts`.
	 * @return string[] Unique relative paths such as `inter-400.woff2`.
	 */
	public static function find_urls( string $text, string $fonts_url ): array {
		preg_match_all( self::url_pattern( $fonts_url ), $text, $matches );

		return array_values( array_unique( $matches[1] ) );
	}

	/**
	 * Reads a font path from a whole URL.
	 *
	 * @param string $url       A value such as a font face `src`.
	 * @param string $fonts_url Base URL of the fonts directory.
	 * @return string|null The path relative to the fonts directory, or null when the URL is anywhere else, so it stays as it is.
	 */
	public static function relative_path( string $url, string $fonts_url ): ?string {
		return 1 === preg_match( '#^' . self::url_start( $fonts_url ) . '(' . self::PATH_CHARACTERS . ')$#i', $url, $found ) ? $found[1] : null;
	}

	/**
	 * Replaces font file URLs with portable font paths.
	 *
	 * @param string $text      Block markup or JSON.
	 * @param string $fonts_url Base URL of the fonts directory.
	 * @return string The text with portable paths.
	 */
	public static function to_portable( string $text, string $fonts_url ): string {
		return (string) preg_replace_callback(
			self::url_pattern( $fonts_url ),
			static fn( array $found ): string => self::PREFIX . $found[1],
			$text
		);
	}

	/**
	 * Converts one font source from its portable form.
	 *
	 * @param string $src       A font face `src` from source.
	 * @param string $fonts_url Base URL of the fonts directory of the importing site.
	 * @return string The URL of a file in the fonts directory, or an external URL unchanged.
	 */
	public static function source_to_wordpress( string $src, string $fonts_url ): string {
		return str_starts_with( $src, self::PREFIX ) ? rtrim( $fonts_url, '/' ) . '/' . substr( $src, strlen( self::PREFIX ) ) : $src;
	}

	/**
	 * Finds portable font paths in quoted or parenthesized values.
	 *
	 * @param string $text Portable markup or JSON.
	 * @return string[] Unique portable paths, each of which must be a source file.
	 */
	public static function find_portable( string $text ): array {
		preg_match_all( '#(?<=["\'(])(' . preg_quote( self::PREFIX, '#' ) . self::PATH_CHARACTERS . ')#', $text, $matches );

		return array_values( array_unique( $matches[1] ) );
	}

	/**
	 * Replaces portable font paths with URLs of the importing site.
	 *
	 * @param string $text      Portable markup or JSON.
	 * @param string $fonts_url Base URL of the fonts directory of the importing site.
	 * @return string The text with URLs.
	 */
	public static function to_wordpress( string $text, string $fonts_url ): string {
		return (string) preg_replace_callback(
			'#(?<=["\'(])' . preg_quote( self::PREFIX, '#' ) . '#',
			static fn(): string => rtrim( $fonts_url, '/' ) . '/',
			$text
		);
	}

	/**
	 * Builds the pattern for font URLs inside quoted or parenthesized values.
	 *
	 * @param string $fonts_url Base URL of the fonts directory.
	 * @return string PCRE pattern whose first group is the path relative to the fonts directory.
	 */
	private static function url_pattern( string $fonts_url ): string {
		return '#(?<=["\'(])' . self::url_start( $fonts_url ) . '(' . self::PATH_CHARACTERS . ')#i';
	}

	/**
	 * Builds the part of a font URL pattern that precedes the relative path.
	 *
	 * @param string $fonts_url Base URL of the fonts directory.
	 * @return string PCRE fragment matching the URL up to and including the slash after the fonts directory.
	 */
	private static function url_start( string $fonts_url ): string {
		// Ignore the scheme so content authored over http still matches an https site.
		$location = rtrim( (string) preg_replace( '#^https?:#i', '', $fonts_url ), '/' );

		return '(?:https?:)?' . preg_quote( $location, '#' ) . '/';
	}
}
