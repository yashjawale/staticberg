<?php
/**
 * Converts links to the site between a WordPress installation and portable source.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

use Staticberg\Build\UrlParser;

/**
 * Keeps source links relative to the site's home, wherever WordPress is installed.
 *
 * Source never contains the authoring URL: a link to `https://author.test/blog/about/` is stored as `/about/`,
 * which the static build rewrites for the destination. A WordPress installed below a path needs that path
 * back, so import writes `/blog/about/` there and export removes it again.
 *
 * Absolute URLs are converted in any quoted or parenthesized value, as media references are. Root-relative
 * ones are changed only where they are links (tag attributes, `url()`, and URL block attributes), because a
 * quoted path such as `"/etc/hosts"` in the text of a page must stay as written.
 */
final class SiteLinks {
	/**
	 * Tag attributes that hold a URL.
	 *
	 * @var string
	 */
	private const ATTRIBUTES = 'href|src|action|formaction|poster|data';

	/**
	 * Keys of block attributes and global styles that hold a URL.
	 *
	 * @var string
	 */
	private const KEYS = 'url|href|src|poster|mediaUrl|mediaLink';

	/**
	 * A tag with its attributes. A `>` inside a quoted value does not end it.
	 *
	 * @var string
	 */
	private const TAG = '#<[a-z][a-z0-9-]*(?=[\s/>])(?:"[^"]*"|\'[^\']*\'|[^"\'<>])*>#i';

	/**
	 * Makes same-site links in block markup relative to the site's home.
	 *
	 * @param string $content  Block markup.
	 * @param string $home_url The site's home URL, optionally with a path.
	 * @return string Portable block markup.
	 */
	public static function to_portable( string $content, string $home_url ): string {
		// Before the absolute URLs, so that a page whose own address repeats the folder's name keeps it.
		return self::absolute_to_portable( self::map_markup( $content, self::remover( $home_url ) ), $home_url );
	}

	/**
	 * Makes same-site URLs in a global styles document relative to the site's home.
	 *
	 * @param string $json     Encoded styles.
	 * @param string $home_url The site's home URL, optionally with a path.
	 * @return string Portable JSON.
	 */
	public static function json_to_portable( string $json, string $home_url ): string {
		return self::absolute_to_portable( self::map_json( $json, self::remover( $home_url ) ), $home_url );
	}

	/**
	 * Points portable links in block markup at a site installed below a path.
	 *
	 * @param string $content  Portable block markup.
	 * @param string $home_url The importing site's home URL.
	 * @return string Markup for that site; unchanged when its home is the domain root.
	 */
	public static function to_wordpress( string $content, string $home_url ): string {
		$path = self::home_path( $home_url );

		return '' === $path ? $content : self::map_markup( $content, static fn( string $url ): string => $path . $url );
	}

	/**
	 * Points portable URLs in a global styles document at a site installed below a path.
	 *
	 * @param string $json     Portable JSON.
	 * @param string $home_url The importing site's home URL.
	 * @return string JSON for that site; unchanged when its home is the domain root.
	 */
	public static function json_to_wordpress( string $json, string $home_url ): string {
		$path = self::home_path( $home_url );

		return '' === $path ? $json : self::map_json( $json, static fn( string $url ): string => $path . $url );
	}

	/**
	 * Replaces `https://author.test/about/` with `/about/` when `https://author.test/` is the site's address.
	 *
	 * @param string $content  Block markup or JSON.
	 * @param string $home_url The site's home URL, optionally with a path.
	 * @return string Content whose same-site absolute links are root-relative.
	 */
	private static function absolute_to_portable( string $content, string $home_url ): string {
		// Ignore the scheme and trailing slash. The lookahead stops "author.test:80" and "author.test.evil" from matching "author.test".
		$location = rtrim( (string) preg_replace( '#^https?:#i', '', $home_url ), '/' );

		return (string) preg_replace( '#(?<=["\'(])(?:https?:)?' . preg_quote( $location, '#' ) . '(?![\w.:-])/?#i', '/', $content );
	}

	/**
	 * Gets the folder a site is installed in.
	 *
	 * @param string $home_url The site's home URL.
	 * @return string Path such as `/blog`, or an empty string at the domain root.
	 */
	private static function home_path( string $home_url ): string {
		return rtrim( (string) UrlParser::parse( $home_url, PHP_URL_PATH ), '/' );
	}

	/**
	 * Builds the change that takes the installation folder off a root-relative URL.
	 *
	 * @param string $home_url The site's home URL.
	 * @return \Closure `fn( string $url ): string`.
	 */
	private static function remover( string $home_url ): \Closure {
		$path = self::home_path( $home_url );

		return static function ( string $url ) use ( $path ): string {
			// Only a whole folder name counts: `/blogger` is not below `/blog`.
			if ( '' === $path || 1 !== preg_match( '#^' . preg_quote( $path, '#' ) . '(?=$|[/?\#])/?#', $url, $found ) ) {
				return $url;
			}

			return '/' . substr( $url, strlen( $found[0] ) );
		};
	}

	/**
	 * Changes the root-relative links of block markup.
	 *
	 * @param string   $content Block markup.
	 * @param \Closure $change  Receives a URL that starts with one slash and returns its replacement.
	 * @return string Changed markup.
	 */
	private static function map_markup( string $content, \Closure $change ): string {
		$content = (string) preg_replace_callback(
			BlockComments::DELIMITER,
			static fn( array $block ): string => str_replace( $block['attrs'], self::map_json( $block['attrs'], $change ), $block[0] ),
			$content
		);

		return (string) preg_replace_callback(
			self::TAG,
			static fn( array $tag ): string => self::map_tag( $tag[0], $change ),
			$content
		);
	}

	/**
	 * Changes the root-relative links of one tag.
	 *
	 * @param string   $tag    Tag with its attributes.
	 * @param \Closure $change See {@see self::map_markup()}.
	 * @return string Changed tag.
	 */
	private static function map_tag( string $tag, \Closure $change ): string {
		$tag = (string) preg_replace_callback(
			'#(?<=\s)((?:' . self::ATTRIBUTES . ')\s*=\s*["\'])(/(?!/)[^"\']*)#i',
			static fn( array $found ): string => $found[1] . $change( $found[2] ),
			$tag
		);
		$tag = (string) preg_replace_callback(
			'#(?<=\s)(srcset\s*=\s*(["\']))(.*?)\2#is',
			static fn( array $found ): string => $found[1] . preg_replace_callback(
				'#(^\s*|,\s*)(/(?!/)[^\s,]*)#',
				static fn( array $candidate ): string => $candidate[1] . $change( $candidate[2] ),
				$found[3]
			) . $found[2],
			$tag
		);

		return self::map_css( $tag, $change );
	}

	/**
	 * Changes the root-relative URLs of block attributes or styles.
	 *
	 * @param string   $json   Encoded JSON, edited as text so that nothing else in it changes.
	 * @param \Closure $change See {@see self::map_markup()}.
	 * @return string Changed JSON.
	 */
	private static function map_json( string $json, \Closure $change ): string {
		$json = (string) preg_replace_callback(
			'#("(?:' . self::KEYS . ')"\s*:\s*")(/(?!/)[^"\\\\]*)#',
			static fn( array $found ): string => $found[1] . $change( $found[2] ),
			$json
		);

		return self::map_css( $json, $change );
	}

	/**
	 * Changes the root-relative URLs of CSS `url()` values, however their quotes are written.
	 *
	 * @param string   $css    A tag or JSON that holds CSS.
	 * @param \Closure $change See {@see self::map_markup()}.
	 * @return string Changed text.
	 */
	private static function map_css( string $css, \Closure $change ): string {
		return (string) preg_replace_callback(
			'#(url\(\s*(?:\\\\?["\']|&quot;|&\#0?39;)?)(/(?!/)[^"\'()\s&\\\\]*)#i',
			static fn( array $found ): string => $found[1] . $change( $found[2] ),
			$css
		);
	}
}
