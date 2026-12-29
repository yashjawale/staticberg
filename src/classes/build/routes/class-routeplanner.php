<?php
/**
 * Maps discovered WordPress routes to safe static output paths.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Plans deterministic output paths for a finite set of published routes.
 */
final class RoutePlanner {
	/**
	 * Static XML file written next to each WordPress feed, keyed by feed format; `''` is the default feed at `/feed/`.
	 *
	 * Some static hosts serve directory indexes as HTML, so feed discovery links point at these files instead.
	 */
	public const FEED_ALIASES = array(
		''     => 'feed.xml',
		'rss2' => 'feed-rss2.xml',
		'rss'  => 'feed-rss.xml',
		'rdf'  => 'feed-rdf.xml',
		'atom' => 'feed-atom.xml',
	);

	/**
	 * Tells whether robots.txt has to be fetched by its query form, `?robots=1`.
	 *
	 * WordPress answers `/robots.txt` through a rewrite rule, which it adds only with pretty permalinks and only
	 * for a site whose home is at the domain root. Elsewhere that address is not served.
	 *
	 * @param string $home_url            The site's home URL.
	 * @param string $permalink_structure Stored permalink structure, empty for plain permalinks.
	 * @return bool True when `/robots.txt` cannot be requested directly.
	 */
	public static function needs_robots_query( string $home_url, string $permalink_structure ): bool {
		$parts = UrlParser::parse( $home_url );

		return '' === $permalink_structure || '' !== trim( (string) ( $parts['path'] ?? '' ), '/' );
	}

	/**
	 * Maps one URL to its output route, or null when it cannot be an exported route.
	 *
	 * Feed and sitemap entries may point anywhere, so a URL that would make `plan()` throw is treated as "not a route".
	 *
	 * @param string $site_url WordPress homepage URL.
	 * @param string $url      URL to map.
	 * @return array{url: string, path: string}|null Planned route record, or null for an external, unsafe, or empty URL.
	 */
	public function plan_one( string $site_url, string $url ): ?array {
		if ( '' === trim( $url ) ) {
			return null;
		}

		try {
			return $this->plan( $site_url, array( trim( $url ) ) )[0] ?? null;
		} catch ( RenderException $exception ) {
			return null;
		}
	}

	/**
	 * Maps same-site route URLs to directory-index output paths.
	 *
	 * @param string   $site_url WordPress homepage URL.
	 * @param string[] $urls Discovered public route URLs.
	 * @return list<array{url: string, path: string}> Planned route records.
	 * @throws RenderException When URLs are invalid, unsafe, external, or collide.
	 */
	public function plan( string $site_url, array $urls ): array {
		$site = UrlParser::parse( $site_url );
		if ( ! is_array( $site ) || empty( $site['host'] ) ) {
			throw new RenderException( 'invalid_site_url', 'The WordPress site URL is invalid.' );
		}

		$routes = array();
		foreach ( array_unique( $urls ) as $url ) {
			$parts = UrlParser::parse( $url );
			if ( ! is_array( $parts ) || strtolower( $parts['host'] ?? '' ) !== strtolower( $site['host'] ) ) {
				throw new RenderException( 'route_outside_site', 'A published route could not be mapped to the WordPress site.' );
			}

			// WordPress subdirectory prefixes belong to the authoring install, not the published route tree.
			$path     = UrlParser::strip_base_path( $parts['path'] ?? '/', $site['path'] ?? '' );
			$relative = trim( rawurldecode( $path ), '/' );
			$query    = array();
			if ( isset( $parts['query'] ) ) {
				parse_str( $parts['query'], $query );
			}
			$resolved = ( new QueryRouteMapper() )->resolve( $query );
			$paged    = $resolved['paged'];
			if ( null !== $resolved['path'] ) {
				$relative = $resolved['path'];
			}
			// Query-style URLs have no static-host routing semantics; serialize supported routes to stable paths.
			if ( $paged > 1 ) {
				$relative = ( '' === $relative ? '' : $relative . '/' ) . 'page/' . $paged;
			}
			$segments = '' === $relative ? array() : explode( '/', $relative );
			if ( str_contains( $relative, '\\' ) || str_contains( $relative, "\0" ) || in_array( '.', $segments, true ) || in_array( '..', $segments, true ) ) {
				throw new RenderException( 'unsafe_route_path', 'A published route contains an unsafe output path.' );
			}

			// Keep machine-readable endpoints as files; serve page routes through directory indexes.
			$basename    = basename( $relative );
			$output_path = preg_match( '/\.(?:xml|txt)$/i', $basename )
				? $relative
				: ( '' === $relative ? '' : $relative . '/' ) . 'index.html';
			if ( isset( $routes[ $output_path ] ) ) {
				throw new RenderException( 'route_collision', 'Two published routes map to the same static output path.' );
			}

			$routes[ $output_path ] = array(
				'url'  => $url,
				'path' => $output_path,
			);
		}

		return array_values( $routes );
	}

	/**
	 * Returns the address a route is linked by, the reverse of planning its output path.
	 *
	 * @param string $path Output path such as `about/index.html`.
	 * @return string Path beginning with `/`, such as `/about/`.
	 */
	public static function address( string $path ): string {
		return '/' . preg_replace( '#(^|/)index\.html$#', '$1', $path );
	}
}
