<?php
/**
 * Copies local assets referenced by rendered site routes.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Traits\Singleton;

/**
 * Collects local resources referenced by rendered pages and feeds.
 */
final class AssetCollector {
	use Singleton;

	/** Maximum response body size accepted for one local asset. */
	private const MAX_ASSET_BYTES = 100 * 1024 * 1024;

	/**
	 * Copies HTML-referenced same-site resources into the output directory.
	 *
	 * @param string      $html           Rendered homepage markup.
	 * @param string      $source_url     WordPress site URL.
	 * @param string      $output_dir     Existing output directory.
	 * @param string|null $request_url    Optional reachable HTTP endpoint for the WordPress site.
	 * @param string|null $reference_base Optional URL used to resolve relative asset references.
	 * @param string|null $destination_url Published URL used to rewrite copied stylesheet URLs.
	 * @return array<int, string> Relative output paths of copied assets.
	 * @throws RenderException When a required local asset cannot be retrieved or safely written.
	 */
	public function collect( string $html, string $source_url, string $output_dir, ?string $request_url = null, ?string $reference_base = null, ?string $destination_url = null ): array {
		return $this->collect_references( ( new AssetReferenceExtractor() )->extract( $html ), $source_url, $output_dir, $request_url, $reference_base ?? $source_url, $destination_url );
	}

	/**
	 * Copies same-site assets referenced in XML feed content fields.
	 *
	 * @param string      $xml         Rendered XML feed.
	 * @param string      $source_url  WordPress site URL.
	 * @param string      $output_dir  Existing output directory.
	 * @param string|null $request_url Optional reachable HTTP endpoint for the WordPress site.
	 * @param string|null $reference_base Optional URL used to resolve relative asset references.
	 * @param string|null $destination_url Published URL used to rewrite copied stylesheet URLs.
	 * @return string[] Relative output paths of copied assets.
	 * @throws RenderException When a required local asset cannot be retrieved or safely written.
	 */
	public function collect_xml( string $xml, string $source_url, string $output_dir, ?string $request_url = null, ?string $reference_base = null, ?string $destination_url = null ): array {
		return $this->collect_references( ( new AssetReferenceExtractor() )->extract_xml( $xml ), $source_url, $output_dir, $request_url, $reference_base ?? $source_url, $destination_url );
	}

	/**
	 * Copies a list of references into a validated output directory.
	 *
	 * @param string[]    $assets      Referenced asset URLs.
	 * @param string      $source_url  WordPress site URL.
	 * @param string      $output_dir  Existing output directory.
	 * @param string|null $request_url Optional reachable HTTP endpoint for the WordPress site.
	 * @param string      $reference_base URL used to resolve relative asset references.
	 * @param string|null $destination_url Published URL used to rewrite copied stylesheet URLs.
	 * @return string[] Relative output paths of copied assets.
	 * @throws RenderException When a required local asset cannot be retrieved or safely written.
	 */
	private function collect_references( array $assets, string $source_url, string $output_dir, ?string $request_url, string $reference_base, ?string $destination_url ): array {
		$source = wp_parse_url( $source_url );
		if ( ! is_array( $source ) || empty( $source['host'] ) || ! is_dir( $output_dir ) || ! wp_is_writable( $output_dir ) ) {
			throw new RenderException( 'invalid_asset_target', 'Asset collection received an invalid source URL or output directory.' );
		}

		$copied      = array();
		$processed   = array();
		$asset_index = 0;
		// Stylesheets and manifests append their own dependencies here; processed URLs prevent duplicate fetches and import cycles.
		// A cursor avoids repeatedly reindexing the pending dependency list as recursive references are appended.
		while ( isset( $assets[ $asset_index ] ) ) {
			$asset_url = $this->resolve_reference_url( (string) $assets[ $asset_index++ ], $reference_base );
			if ( null === $asset_url ) {
				continue;
			}
			if ( isset( $processed[ $asset_url ] ) ) {
				continue;
			}
			$processed[ $asset_url ] = true;
			$asset                   = $this->resolve_local_url( $asset_url, $source );
			if ( null === $asset ) {
				continue;
			}

			$relative_path = $this->get_safe_relative_path( $asset, $source );
			if ( isset( $copied[ $relative_path ] ) ) {
				continue;
			}
			$destination  = trailingslashit( $output_dir ) . $relative_path;
			$newly_copied = false;
			if ( is_file( $destination ) ) {
				$copied[ $relative_path ] = true;
			} else {
				$this->copy_asset( $asset, $source, $request_url, $output_dir, $relative_path );
				$copied[ $relative_path ] = true;
				$newly_copied             = true;
			}

			if ( $newly_copied && str_ends_with( strtolower( $relative_path ), '.css' ) ) {
				$this->process_stylesheet( $destination, $asset, $source, $reference_base, $assets, $destination_url );
			}

			if ( str_ends_with( strtolower( $relative_path ), '.webmanifest' ) ) {
				// The manifest is a local asset fetched from the same-site endpoint above.
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the manifest from the private staging directory to discover its local icon assets.
				$manifest_json = file_get_contents( $destination );
				if ( false !== $manifest_json ) {
					$manifest_url = ( $asset['scheme'] ?? $source['scheme'] ?? 'https' ) . '://' . ( $asset['host'] ?? $source['host'] ) . ( isset( $asset['port'] ) ? ':' . $asset['port'] : '' ) . ( $asset['path'] ?? '/' );
					if ( isset( $asset['query'] ) ) {
						$manifest_url .= '?' . $asset['query'];
					}
					foreach ( ( new WebManifestReferenceExtractor() )->extract( $manifest_json, $manifest_url ) as $reference ) {
						$assets[] = $reference;
					}
				}
			}
		}

		return array_keys( $copied );
	}

	/**
	 * Discovers nested stylesheet resources and rewrites source URLs in the copied CSS.
	 *
	 * @param string               $destination      Staged stylesheet path.
	 * @param array<string, mixed> $asset            Parsed stylesheet URL.
	 * @param array<string, mixed> $source           Parsed WordPress site URL.
	 * @param string               $reference_base   Current route URL.
	 * @param string[]             $pending_assets   Pending references updated by reference.
	 * @param string|null          $destination_url  Published site URL.
	 * @throws RenderException When stylesheet reading or rewriting fails.
	 */
	private function process_stylesheet( string $destination, array $asset, array $source, string $reference_base, array &$pending_assets, ?string $destination_url ): void {
		// The stylesheet was fetched into the private build staging directory above.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a fetched CSS file to discover its nested resources.
		$css = file_get_contents( $destination );
		if ( false === $css ) {
			throw new RenderException( 'output_io_failed', 'A copied stylesheet could not be read for its dependencies.' );
		}

		$stylesheet_url = $this->get_asset_url( $asset, $source, $reference_base );
		foreach ( ( new CssReferenceExtractor() )->extract( $css ) as $reference ) {
			$resolved = $this->resolve_reference_url( $reference, $stylesheet_url );
			if ( null !== $resolved ) {
				$pending_assets[] = $resolved;
			}
		}

		if ( null !== $destination_url ) {
			$css = UrlRewriter::get_instance()->rewrite_css( $css, home_url( '/' ), $destination_url );
			// Build output is a private local staging tree; WP_Filesystem would require interactive credentials.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Rewrite CSS in the private build staging directory.
			if ( false === file_put_contents( $destination, $css, LOCK_EX ) ) {
				throw new RenderException( 'output_io_failed', 'A copied stylesheet could not be rewritten for static output.' );
			}
		}
	}

	/**
	 * Creates an absolute public URL for an asset, resolving path-only references against their base.
	 *
	 * @param array<string, mixed> $asset          Parsed asset URL.
	 * @param array<string, mixed> $source         Parsed site URL.
	 * @param string               $reference_base URL against which a relative asset is resolved.
	 * @return string Absolute asset URL.
	 */
	private function get_asset_url( array $asset, array $source, string $reference_base ): string {
		$url = ( $asset['scheme'] ?? $source['scheme'] ?? 'https' ) . '://' . ( $asset['host'] ?? $source['host'] ) . ( isset( $asset['port'] ) ? ':' . $asset['port'] : '' ) . ( $asset['path'] ?? '/' );
		if ( isset( $asset['query'] ) ) {
			$url .= '?' . $asset['query'];
		}

		return $this->resolve_reference_url( $url, $reference_base ) ?? $url;
	}

	/**
	 * Resolves relative asset references using the browser's URL path rules.
	 *
	 * @param string $url  Asset reference.
	 * @param string $base Page or stylesheet URL.
	 * @return string|null Absolute URL, or null for non-fetchable schemes and fragments.
	 */
	private function resolve_reference_url( string $url, string $base ): ?string {
		if ( '' === $url || str_starts_with( $url, '#' ) || str_starts_with( strtolower( $url ), 'data:' ) || str_starts_with( strtolower( $url ), 'blob:' ) ) {
			return null;
		}

		$reference = wp_parse_url( $url );
		$base_url  = wp_parse_url( $base );
		if ( false === $reference || ! is_array( $base_url ) || empty( $base_url['host'] ) || empty( $base_url['scheme'] ) ) {
			return null;
		}
		if ( isset( $reference['scheme'] ) ) {
			return in_array( strtolower( $reference['scheme'] ), array( 'http', 'https' ), true ) ? $url : null;
		}

		$origin = $base_url['scheme'] . '://' . $base_url['host'] . ( isset( $base_url['port'] ) ? ':' . $base_url['port'] : '' );
		if ( str_starts_with( $url, '//' ) ) {
			return $base_url['scheme'] . ':' . $url;
		}
		$path = $reference['path'] ?? '';
		if ( '' === $path ) {
			return null;
		}
		$path      = rawurldecode( $path );
		$base_path = $base_url['path'] ?? '/';
		if ( str_starts_with( $path, '/' ) ) {
			$segments = array();
		} else {
			$directory = str_ends_with( $base_path, '/' ) ? rtrim( $base_path, '/' ) : dirname( $base_path );
			$directory = trim( $directory, '/' );
			$segments  = '' === $directory ? array() : explode( '/', $directory );
		}
		foreach ( explode( '/', trim( $path, '/' ) ) as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			}
			if ( '..' === $segment ) {
				if ( empty( $segments ) ) {
					return null;
				}
				array_pop( $segments );
				continue;
			}
			$segments[] = $segment;
		}

		$resolved = $origin . '/' . implode( '/', $segments );
		if ( isset( $reference['query'] ) ) {
			$resolved .= '?' . $reference['query'];
		}

		return $resolved;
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
				'limit_response_size' => self::MAX_ASSET_BYTES,
				'headers'             => $headers,
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			throw new RenderException( 'asset_request_failed', 'A required local asset could not be retrieved.' );
		}
		$body            = (string) wp_remote_retrieve_body( $response );
		$content_length  = wp_remote_retrieve_header( $response, 'content-length' );
		$reported_length = is_numeric( $content_length ) ? (int) $content_length : null;
		// A capped response can look successful; reject it when its declared size proves the body was truncated.
		if ( strlen( $body ) > self::MAX_ASSET_BYTES || ( null !== $reported_length && $reported_length > self::MAX_ASSET_BYTES ) || ( strlen( $body ) === self::MAX_ASSET_BYTES && null === $reported_length ) ) {
			throw new RenderException( 'asset_too_large', 'A required local asset exceeded the maximum supported size.' );
		}

		$destination = trailingslashit( $output_dir ) . $relative_path;
		if ( ! wp_mkdir_p( dirname( $destination ) ) ) {
			throw new RenderException( 'output_io_failed', 'The output directory for a local asset could not be created.' );
		}

		// Build output is a private local staging tree; WP_Filesystem would require interactive credentials.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write fetched assets to private build output without interactive WP_Filesystem credentials.
		$bytes = file_put_contents( $destination, $body, LOCK_EX );
		if ( false === $bytes ) {
			throw new RenderException( 'output_io_failed', 'A required local asset could not be written.' );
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
			// Fetch through the reachable endpoint while preserving WordPress's configured host for virtual-host routing.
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

		if ( isset( $parts['host'] ) ) {
			if ( strtolower( $parts['host'] ) !== strtolower( $source['host'] ) ) {
				return null;
			}
			if ( isset( $parts['port'], $source['port'] ) && (int) $parts['port'] !== (int) $source['port'] ) {
				return null;
			}
			if ( isset( $parts['port'] ) !== isset( $source['port'] ) ) {
				return null;
			}
		}

		$parts['path'] = $parts['path'] ?? '/';
		return $parts;
	}

	/**
	 * Converts a URL path into a traversal-safe relative filesystem path.
	 *
	 * @param array<string, mixed> $url    Parsed asset URL.
	 * @param array<string, mixed> $source Parsed WordPress site URL.
	 * @return string Safe relative path.
	 * @throws RenderException When the URL path attempts to escape the output directory.
	 */
	private function get_safe_relative_path( array $url, array $source ): string {
		$path        = rawurldecode( (string) $url['path'] );
		$source_path = rtrim( rawurldecode( (string) ( $source['path'] ?? '' ) ), '/' );
		// Routes are rooted at the WordPress site, so remove its install prefix from copied asset paths too.
		if ( '' !== $source_path && ( $path === $source_path || str_starts_with( $path, $source_path . '/' ) ) ) {
			$path = substr( $path, strlen( $source_path ) );
		}
		$pieces = explode( '/', ltrim( $path, '/' ) );
		if ( '' === $path || str_contains( $path, "\0" ) || str_contains( $path, '\\' ) || str_contains( $path, ':' ) || in_array( '..', $pieces, true ) || in_array( '.', $pieces, true ) ) {
			throw new RenderException( 'unsafe_asset_path', 'A local asset URL contains an unsafe path.' );
		}

		return implode( '/', $pieces );
	}
}
