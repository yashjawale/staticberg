<?php
/**
 * Extracts URL references from CSS stylesheets.
 *
 * @package Staticberg
 */

namespace Staticberg\Assets;

/**
 * Finds resources referenced through CSS url() and @import syntax.
 */
final class CssReferenceExtractor {
	/**
	 * Extracts CSS resource URLs while ignoring comments and inline data.
	 *
	 * @param string $css Stylesheet text.
	 * @return string[] Referenced resource URLs.
	 */
	public function extract( string $css ): array {
		// Ignore commented-out declarations so they do not trigger unnecessary asset fetches.
		$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
		// The following scans accept quoted and unquoted url() values plus quoted @import targets.
		$urls = array();
		preg_match_all( '/url\(\s*(?:(["\'])(.*?)\1|([^)]*?))\s*\)/is', $css, $matches, PREG_SET_ORDER );
		foreach ( $matches as $match ) {
			$url = $this->normalize_reference( '' !== $match[2] ? $match[2] : $match[3] );
			if ( $this->is_fetchable( $url ) ) {
				$urls[] = $url;
			}
		}

		preg_match_all( '/@import\s+(?:(["\'])(.*?)\1)/is', $css, $imports, PREG_SET_ORDER );
		foreach ( $imports as $import ) {
			$url = $this->normalize_reference( $import[2] );
			if ( $this->is_fetchable( $url ) ) {
				$urls[] = $url;
			}
		}

		return array_values( array_unique( $urls ) );
	}

	/**
	 * Unescapes common CSS string escapes surrounding a URL.
	 *
	 * @param string $url CSS URL token.
	 * @return string Normalized URL.
	 */
	private function normalize_reference( string $url ): string {
		$url = trim( $url, " \t\n\r\0\x0B\"'" );
		// CSS escapes only special characters used in URL tokens; unrelated backslashes stay intact.
		return (string) preg_replace( '/\\\\([\\\\\"\'()])/', '$1', $url );
	}

	/**
	 * Checks whether a token denotes a fetchable resource rather than a fragment or data URL.
	 *
	 * @param string $url Normalized CSS URL.
	 * @return bool Whether the URL should be considered for collection.
	 */
	private function is_fetchable( string $url ): bool {
		return '' !== $url
			&& ! str_starts_with( $url, '#' )
			&& ! str_starts_with( strtolower( $url ), 'data:' )
			&& ! str_starts_with( strtolower( $url ), 'blob:' )
			&& ! str_starts_with( strtolower( $url ), 'var(' );
	}
}
