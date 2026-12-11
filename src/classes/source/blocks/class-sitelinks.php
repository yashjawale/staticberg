<?php
/**
 * Removes the authoring site's address from links in block markup.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Turns absolute links to the exporting site into root-relative links.
 *
 * Source never contains the authoring URL. The static build already treats root-relative links as
 * same-site and rewrites them for the destination, so import leaves them unchanged. As with media
 * references, only quoted or parenthesized values change.
 */
final class SiteLinks {
	/**
	 * Replaces `https://author.test/about/` with `/about/` when `https://author.test/` is the site's address.
	 *
	 * @param string $content  Block markup.
	 * @param string $home_url The site's home URL, optionally with a path.
	 * @return string Markup whose same-site links are root-relative.
	 */
	public static function to_portable( string $content, string $home_url ): string {
		// Ignore the scheme and trailing slash. The lookahead stops "author.test:80" and "author.test.evil" from matching "author.test".
		$location = rtrim( (string) preg_replace( '#^https?:#i', '', $home_url ), '/' );

		return (string) preg_replace( '#(?<=["\'(])(?:https?:)?' . preg_quote( $location, '#' ) . '(?![\w.:-])/?#i', '/', $content );
	}
}
