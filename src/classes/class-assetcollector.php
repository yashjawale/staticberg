<?php
/**
 * Copies local assets referenced by the rendered homepage.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Traits\Singleton;

/**
 * Collects local image, stylesheet, and script dependencies for one page.
 */
final class AssetCollector {
	use Singleton;

	/**
	 * Copies HTML-referenced same-site resources into the output directory.
	 *
	 * @param string      $html           Rendered homepage markup.
	 * @param string      $source_url     WordPress site URL.
	 * @param string      $output_dir     Existing output directory.
	 * @param string|null $request_url    Optional reachable HTTP endpoint for the WordPress site.
	 * @return array<int, string> Relative output paths of copied assets.
	 * @throws RenderException When a required local asset cannot be retrieved or safely written.
	 */
	public function collect( string $html, string $source_url, string $output_dir, ?string $request_url = null ): array {
		$source = wp_parse_url( $source_url );
		if ( ! is_array( $source ) || empty( $source['host'] ) || ! is_dir( $output_dir ) || ! wp_is_writable( $output_dir ) ) {
			throw new RenderException( 'Asset collection received an invalid source URL or output directory.', 8 );
		}

		$assets = $this->extract_asset_urls( $html );
		$copied = array();
		foreach ( array_unique( $assets ) as $asset_url ) {
			$asset = $this->resolve_local_url( $asset_url, $source );
			if ( null === $asset ) {
				continue;
			}

			$relative_path = $this->get_safe_relative_path( $asset );
			if ( isset( $copied[ $relative_path ] ) ) {
				continue;
			}
			$destination = trailingslashit( $output_dir ) . $relative_path;
			if ( is_file( $destination ) ) {
				$copied[ $relative_path ] = true;
				continue;
			}

			$this->copy_asset( $asset, $source, $request_url, $output_dir, $relative_path );
			$copied[ $relative_path ] = true;
		}

		return array_keys( $copied );
	}

	/**
	 * Parses markup and extracts URL references to local page assets.
	 *
	 * @param string $html Rendered page markup.
	 * @return array<int, string> URLs referenced by asset-bearing markup.
	 * @throws RenderException When the HTML cannot be parsed.
	 */
	private function extract_asset_urls( string $html ): array {
		$previous = libxml_use_internal_errors( true );
		$document = new \DOMDocument( '1.0', 'UTF-8' );
		$loaded   = $document->loadHTML( $html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $loaded ) {
			throw new RenderException( 'The homepage could not be parsed for assets.', 9 );
		}

		$assets = array();
		foreach ( $document->getElementsByTagName( '*' ) as $element ) {
			// DOMElement exposes this native property in camelCase.
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement exposes the native tagName property in camelCase.
			$tag = strtolower( $element->tagName );
			if ( in_array( $tag, array( 'img', 'script', 'source', 'video', 'audio', 'track', 'input' ), true ) && $element->hasAttribute( 'src' ) ) {
				$assets[] = $element->getAttribute( 'src' );
			}
			if ( 'link' === $tag && $element->hasAttribute( 'href' ) && preg_match( '/\bstylesheet\b/i', $element->getAttribute( 'rel' ) ) ) {
				$assets[] = $element->getAttribute( 'href' );
			}
			if ( $element->hasAttribute( 'poster' ) ) {
				$assets[] = $element->getAttribute( 'poster' );
			}
			foreach ( array( 'srcset', 'imagesrcset' ) as $srcset_attribute ) {
				// A data URL contains a comma, so splitting its candidate list would create false asset URLs.
				if ( $element->hasAttribute( $srcset_attribute ) && ! preg_match( '/(?:^|,)\s*data:/i', $element->getAttribute( $srcset_attribute ) ) ) {
					foreach ( explode( ',', $element->getAttribute( $srcset_attribute ) ) as $candidate ) {
						$parts = preg_split( '/\s+/', trim( $candidate ), 2 );
						if ( ! empty( $parts[0] ) ) {
							$assets[] = $parts[0];
						}
					}
				}
			}
			if ( in_array( $tag, array( 'script', 'style' ), true ) ) {
				// DOMElement exposes this native property in camelCase.
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement exposes the native textContent property in camelCase.
				$inline_content = $element->textContent;
				preg_match_all( '#https?://[^/\s"\']+/(?:wp-content|wp-includes)/[^\s"\']+#', $inline_content, $inline_urls );
				$assets = array_merge( $assets, $inline_urls[0] );
			}
		}

		return $assets;
	}

	/**
	 * Fetches one asset and writes it beneath the build output directory.
	 *
	 * @param array<string, mixed> $asset        Parsed local asset URL.
	 * @param array<string, mixed> $source       Parsed WordPress site URL.
	 * @param string|null          $request_url  Optional reachable WordPress endpoint.
	 * @param string               $output_dir   Existing build output directory.
	 * @param string               $relative_path Safe output path for the asset.
	 * @throws RenderException When fetching or writing the asset fails.
	 */
	private function copy_asset( array $asset, array $source, ?string $request_url, string $output_dir, string $relative_path ): void {
		[ $fetch_url, $headers ] = $this->get_fetch_target( $asset, $source, $request_url );
		$response                = wp_remote_get(
			$fetch_url,
			array(
				'timeout'             => 30,
				'redirection'         => 0,
				'limit_response_size' => 20 * MB_IN_BYTES,
				'headers'             => $headers,
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			throw new RenderException( 'A required local homepage asset could not be retrieved.', 10 );
		}

		$destination = trailingslashit( $output_dir ) . $relative_path;
		if ( ! wp_mkdir_p( dirname( $destination ) ) ) {
			throw new RenderException( 'The output directory for a local asset could not be created.', 11 );
		}

		// Build output is a private local staging tree; WP_Filesystem would require interactive credentials.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write fetched assets to private build output without interactive WP_Filesystem credentials.
		$bytes = file_put_contents( $destination, wp_remote_retrieve_body( $response ), LOCK_EX );
		if ( false === $bytes ) {
			throw new RenderException( 'A required local homepage asset could not be written.', 12 );
		}
	}

	/**
	 * Resolves the reachable URL and Host header used to fetch a local asset.
	 *
	 * @param array<string, mixed> $asset       Parsed local asset URL.
	 * @param array<string, mixed> $source      Parsed WordPress site URL.
	 * @param string|null          $request_url Optional reachable WordPress endpoint.
	 * @return array{0: string, 1: array<string, string>} Fetch URL and request headers.
	 */
	private function get_fetch_target( array $asset, array $source, ?string $request_url ): array {
		$scheme    = $asset['scheme'] ?? $source['scheme'] ?? 'https';
		$host      = $asset['host'] ?? $source['host'];
		$port      = $asset['port'] ?? $source['port'] ?? null;
		$fetch_url = $scheme . '://' . $host . ( null !== $port ? ':' . $port : '' ) . ( $asset['path'] ?? '/' );
		if ( isset( $asset['query'] ) ) {
			$fetch_url .= '?' . $asset['query'];
		}
		$headers = array();
		if ( null !== $request_url ) {
			$request = wp_parse_url( $request_url );
			if ( is_array( $request ) && ! empty( $request['host'] ) && ! empty( $request['scheme'] ) ) {
				$fetch_url = $request['scheme'] . '://' . $request['host'] . ( isset( $request['port'] ) ? ':' . $request['port'] : '' ) . ( $asset['path'] ?? '/' );
				if ( isset( $asset['query'] ) ) {
					$fetch_url .= '?' . $asset['query'];
				}
				$headers['Host'] = $source['host'] . ( isset( $source['port'] ) ? ':' . $source['port'] : '' );
			}
		}

		return array( $fetch_url, $headers );
	}

	/**
	 * Parses an asset URL and identifies same-site resources.
	 *
	 * @param string               $url Asset URL.
	 * @param array<string, mixed> $source Parsed source URL.
	 * @return array<string, mixed>|null Parsed URL when local; null for external/non-fetchable resources.
	 */
	private function resolve_local_url( string $url, array $source ): ?array {
		if ( '' === $url || str_starts_with( $url, 'data:' ) || str_starts_with( $url, 'blob:' ) ) {
			return null;
		}

		$parts = wp_parse_url( $url );
		if ( false === $parts ) {
			return null;
		}

		if ( isset( $parts['host'] ) && ( strtolower( $parts['host'] ) !== strtolower( $source['host'] ) || ( $parts['port'] ?? null ) !== ( $source['port'] ?? null ) ) ) {
			return null;
		}

		$parts['path'] = $parts['path'] ?? '/';
		return $parts;
	}

	/**
	 * Converts a URL path into a traversal-safe relative filesystem path.
	 *
	 * @param array<string, mixed> $url Parsed asset URL.
	 * @return string Safe relative path.
	 * @throws RenderException When the URL path attempts to escape the output directory.
	 */
	private function get_safe_relative_path( array $url ): string {
		$path   = rawurldecode( (string) $url['path'] );
		$pieces = explode( '/', ltrim( $path, '/' ) );
		if ( '' === $path || str_contains( $path, "\0" ) || str_contains( $path, '\\' ) || str_contains( $path, ':' ) || in_array( '..', $pieces, true ) || in_array( '.', $pieces, true ) ) {
			throw new RenderException( 'A local asset URL contains an unsafe path.', 13 );
		}

		return implode( '/', $pieces );
	}
}
