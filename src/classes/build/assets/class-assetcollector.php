<?php
/**
 * Copies local assets referenced by rendered site routes.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Source\SourceFilesystem;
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
	 * @param string              $html           Rendered homepage markup.
	 * @param string              $source_url     WordPress site URL.
	 * @param string              $output_dir     Existing output directory.
	 * @param string|null         $request_url    Optional reachable HTTP endpoint for the WordPress site.
	 * @param string|null         $reference_base Optional URL used to resolve relative asset references.
	 * @param string|null         $destination_url Published URL used to rewrite copied stylesheet URLs.
	 * @param array<string, true> $unavailable Paths of script-named files that could not be copied, added to by this call; pass one array for a whole build so each is tried once.
	 * @return array<int, string> Relative output paths of copied assets.
	 * @throws RenderException When the HTML cannot be parsed, or a required local asset cannot be retrieved or has an unsafe path; staged-file failures surface as SourceException.
	 */
	public function collect( string $html, string $source_url, string $output_dir, ?string $request_url = null, ?string $reference_base = null, ?string $destination_url = null, array &$unavailable = array() ): array {
		if ( '' === trim( $html ) ) {
			return array();
		}
		$document  = Markup::load_html( $html ) ?? throw new RenderException( 'invalid_html', 'The rendered HTML could not be parsed for assets.' );
		$extractor = new AssetReferenceExtractor();
		$required  = $extractor->extract_from_document( $document );
		$optional  = array_values( array_diff( $extractor->extract_code_urls( $document ), $required ) );

		return $this->collect_references( $required, $source_url, $output_dir, $request_url, $reference_base ?? $source_url, $destination_url, $optional, $unavailable );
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
	 * @throws RenderException When a required local asset cannot be retrieved or has an unsafe path.
	 * @throws \Staticberg\Source\SourceException When the staged output cannot be read or written.
	 */
	public function collect_xml( string $xml, string $source_url, string $output_dir, ?string $request_url = null, ?string $reference_base = null, ?string $destination_url = null ): array {
		return $this->collect_references( ( new AssetReferenceExtractor() )->extract_xml( $xml ), $source_url, $output_dir, $request_url, $reference_base ?? $source_url, $destination_url );
	}

	/**
	 * Copies a list of references into a validated output directory.
	 *
	 * @param string[]            $assets      Referenced asset URLs.
	 * @param string              $source_url  WordPress site URL.
	 * @param string              $output_dir  Existing output directory.
	 * @param string|null         $request_url Optional reachable HTTP endpoint for the WordPress site.
	 * @param string              $reference_base URL used to resolve relative asset references.
	 * @param string|null         $destination_url Published URL used to rewrite copied stylesheet URLs.
	 * @param string[]            $optional    References whose failure is recorded instead of thrown.
	 * @param array<string, true> $unavailable Paths of optional files that could not be copied, updated in place.
	 * @return string[] Relative output paths of copied assets.
	 * @throws RenderException When a required local asset cannot be retrieved or has an unsafe path; staged-file failures surface as SourceException.
	 */
	private function collect_references( array $assets, string $source_url, string $output_dir, ?string $request_url, string $reference_base, ?string $destination_url, array $optional = array(), array &$unavailable = array() ): array {
		$source = UrlParser::parse( $source_url );
		if ( ! is_array( $source ) || empty( $source['host'] ) || ! is_dir( $output_dir ) || ! wp_is_writable( $output_dir ) ) {
			throw new RenderException( 'invalid_asset_target', 'Asset collection received an invalid source URL or output directory.' );
		}

		$copied      = array();
		$processed   = array();
		$asset_index = 0;
		// Optional references follow the required ones, so a file that is both is fetched as required.
		$is_optional = array();
		foreach ( $optional as $reference ) {
			$is_optional[ count( $assets ) ] = true;
			$assets[]                        = $reference;
		}
		// Stylesheets and manifests append their own dependencies here; processed URLs prevent duplicate fetches and import cycles.
		// A cursor avoids repeatedly reindexing the pending dependency list as recursive references are appended.
		while ( isset( $assets[ $asset_index ] ) ) {
			$skippable = isset( $is_optional[ $asset_index ] );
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

			// Named by URL path until a safe file path exists, so an unsafe one can still be reported.
			$relative_path = ltrim( $asset['path'], '/' );
			try {
				$relative_path = $this->get_safe_relative_path( $asset, $source );
				if ( isset( $copied[ $relative_path ] ) || ( $skippable && isset( $unavailable[ $relative_path ] ) ) ) {
					continue;
				}
				$destination  = trailingslashit( $output_dir ) . $relative_path;
				$newly_copied = ! is_file( $destination );
				if ( $newly_copied ) {
					$this->copy_asset( $asset, $source, $request_url, $output_dir, $relative_path );
				}
			} catch ( RenderException $exception ) {
				if ( ! $skippable ) {
					throw $exception;
				}
				// Code text can hold templates or stale URLs that no visitor loads; the caller warns instead of failing.
				$unavailable[ $relative_path ] = true;
				continue;
			}
			$copied[ $relative_path ] = true;

			if ( $newly_copied && str_ends_with( strtolower( $relative_path ), '.css' ) ) {
				$this->process_stylesheet( $destination, $asset, $source, $assets, $destination_url );
			}

			if ( str_ends_with( strtolower( $relative_path ), '.webmanifest' ) ) {
				// The manifest is a local asset fetched from the same-site endpoint above.
				$manifest_json = SourceFilesystem::read_file( $destination );
				$this->queue_references( ( new WebManifestReferenceExtractor() )->extract( $manifest_json ), $this->get_absolute_url( $asset, $source ), $assets );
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
	 * @param string[]             $pending_assets   Pending references updated by reference.
	 * @param string|null          $destination_url  Published site URL.
	 * @throws RenderException When the stylesheet's URLs cannot be rewritten.
	 * @throws \Staticberg\Source\SourceException When the staged output cannot be read or written.
	 */
	private function process_stylesheet( string $destination, array $asset, array $source, array &$pending_assets, ?string $destination_url ): void {
		// The stylesheet was fetched into the private build staging directory above.
		$css = SourceFilesystem::read_file( $destination );

		$this->queue_references( ( new CssReferenceExtractor() )->extract( $css ), $this->get_absolute_url( $asset, $source ), $pending_assets );

		if ( null !== $destination_url ) {
			SourceFilesystem::write_file( $destination, UrlRewriter::get_instance()->rewrite_css( $css, home_url( '/' ), $destination_url ) );
		}
	}

	/**
	 * Resolves references found inside a stylesheet or manifest and queues them for collection.
	 *
	 * @param string[] $references     References as written in the file.
	 * @param string   $base           URL of the file that contains them; relative references resolve against it, not the route.
	 * @param string[] $pending_assets Pending references updated by reference.
	 */
	private function queue_references( array $references, string $base, array &$pending_assets ): void {
		foreach ( $references as $reference ) {
			$resolved = $this->resolve_reference_url( $reference, $base );
			if ( null !== $resolved ) {
				$pending_assets[] = $resolved;
			}
		}
	}

	/**
	 * Formats a local asset as an absolute URL on the WordPress site.
	 *
	 * @param array<string, mixed> $asset  Parsed local asset URL; it may be root-relative.
	 * @param array<string, mixed> $source Parsed WordPress site URL, which supplies a missing scheme, host, or port.
	 * @return string Absolute asset URL without a fragment.
	 */
	private function get_absolute_url( array $asset, array $source ): string {
		return UrlParser::origin( $asset + $source ) . UrlParser::path_and_query( $asset );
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

		$reference = UrlParser::parse( $url );
		$base_url  = UrlParser::parse( $base );
		if ( false === $reference || ! is_array( $base_url ) || empty( $base_url['host'] ) || empty( $base_url['scheme'] ) ) {
			return null;
		}
		if ( isset( $reference['scheme'] ) ) {
			return in_array( strtolower( $reference['scheme'] ), array( 'http', 'https' ), true ) ? $url : null;
		}

		if ( str_starts_with( $url, '//' ) ) {
			return $base_url['scheme'] . ':' . $url;
		}
		$path = $reference['path'] ?? '';
		if ( '' === $path ) {
			return null;
		}

		// The path stays percent-encoded so the fetch URL matches what a browser would request; copying decodes it once, with its own traversal check.
		$resolved = UrlParser::origin( $base_url ) . UrlParser::resolve_path( $path, $base_url['path'] ?? '/' );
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
	 * @throws RenderException When the asset cannot be fetched or is too large; staged-file failures surface as SourceException.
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
		$body = (string) wp_remote_retrieve_body( $response );
		if ( Renderer::exceeds_size_limit( $response, self::MAX_ASSET_BYTES ) ) {
			throw new RenderException( 'asset_too_large', 'A required local asset exceeded the maximum supported size.' );
		}

		SourceFilesystem::write_file( trailingslashit( $output_dir ) . $relative_path, $body );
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
		$fetch_url = $this->get_absolute_url( $asset, $source );
		$headers   = array();
		if ( null !== $request_url ) {
			// Fetch through the reachable endpoint while preserving WordPress's configured host for virtual-host routing.
			$request = UrlParser::parse( $request_url );
			if ( is_array( $request ) && ! empty( $request['host'] ) && ! empty( $request['scheme'] ) ) {
				$fetch_url       = UrlParser::origin( $request ) . UrlParser::path_and_query( $asset );
				$headers['Host'] = UrlParser::authority( $source );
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
		$parts = UrlParser::parse( $url );
		if ( false === $parts ) {
			return null;
		}

		if ( ! UrlParser::is_same_site( $parts, $source ) ) {
			return null;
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
		// Routes are rooted at the WordPress site, so remove its install prefix from copied asset paths too.
		$path   = UrlParser::strip_base_path( rawurldecode( (string) $url['path'] ), rawurldecode( (string) ( $source['path'] ?? '' ) ) );
		$pieces = explode( '/', ltrim( $path, '/' ) );
		if ( '' === $path || str_contains( $path, "\0" ) || str_contains( $path, '\\' ) || str_contains( $path, ':' ) || in_array( '..', $pieces, true ) || in_array( '.', $pieces, true ) ) {
			throw new RenderException( 'unsafe_asset_path', 'A local asset URL contains an unsafe path.' );
		}

		return implode( '/', $pieces );
	}
}
