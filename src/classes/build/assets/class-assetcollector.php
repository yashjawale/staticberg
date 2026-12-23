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
	 * @param string      $html           Rendered homepage markup.
	 * @param string      $source_url     WordPress site URL.
	 * @param string      $output_dir     Existing output directory.
	 * @param string|null $request_url    Optional reachable HTTP endpoint for the WordPress site.
	 * @param string|null $reference_base Optional URL used to resolve relative asset references.
	 * @param string|null $destination_url Published URL used to rewrite copied stylesheet URLs.
	 * @return array<int, string> Relative output paths of copied assets.
	 * @throws RenderException When the HTML cannot be parsed, or a required local asset cannot be retrieved or has an unsafe path; staged-file failures surface as SourceException.
	 */
	public function collect( string $html, string $source_url, string $output_dir, ?string $request_url = null, ?string $reference_base = null, ?string $destination_url = null ): array {
		$queue = new AssetQueue();
		$this->enqueue_html( $queue, $html, $reference_base ?? $source_url, '' );

		return $this->copy_all( $queue, $source_url, $output_dir, $request_url, $destination_url );
	}

	/**
	 * Queues the resources a rendered page references.
	 *
	 * @param AssetQueue $queue          Queue to add to.
	 * @param string     $html           Rendered page markup.
	 * @param string     $reference_base URL used to resolve relative asset references.
	 * @param string     $page           Output path of the page, for diagnostics.
	 * @throws RenderException When the HTML cannot be parsed.
	 */
	public function enqueue_html( AssetQueue $queue, string $html, string $reference_base, string $page ): void {
		if ( '' === trim( $html ) ) {
			return;
		}
		$document  = Markup::load_html( $html ) ?? throw new RenderException( 'invalid_html', 'The rendered HTML could not be parsed for assets.' );
		$extractor = new AssetReferenceExtractor();
		$required  = $extractor->extract_from_document( $document );
		$optional  = array_values( array_diff( $extractor->extract_code_urls( $document ), $required ) );
		// Optional references follow the required ones, so a file that is both is fetched as required.
		$this->enqueue( $queue, $required, $reference_base, false, $page );
		$this->enqueue( $queue, $optional, $reference_base, true, $page );
	}

	/**
	 * Queues the resources referenced in XML feed content fields.
	 *
	 * @param AssetQueue $queue          Queue to add to.
	 * @param string     $xml            Rendered XML feed.
	 * @param string     $reference_base URL used to resolve relative asset references.
	 * @param string     $page           Output path of the feed, for diagnostics.
	 */
	public function enqueue_xml( AssetQueue $queue, string $xml, string $reference_base, string $page ): void {
		$this->enqueue( $queue, ( new AssetReferenceExtractor() )->extract_xml( $xml ), $reference_base, false, $page );
	}

	/**
	 * Handles the next queued reference, copying it when it is a local file not copied yet.
	 *
	 * Stylesheets and manifests append their own dependencies to the queue; processed URLs prevent duplicate
	 * fetches and import cycles.
	 *
	 * @param AssetQueue          $queue           Queue with a pending reference.
	 * @param string              $source_url      WordPress site URL.
	 * @param string              $output_dir      Existing output directory.
	 * @param string|null         $request_url     Optional reachable HTTP endpoint for the WordPress site.
	 * @param string|null         $destination_url Published URL used to rewrite copied stylesheet URLs.
	 * @param array<string, true> $written         Output paths that routes already wrote, which are not fetched again.
	 * @return array{code: string, target: string, page: string, optional: bool}|null What could not be copied, or null.
	 * @throws RenderException When the source URL or output directory is unusable; staged-file failures surface as SourceException.
	 */
	public function copy_next( AssetQueue $queue, string $source_url, string $output_dir, ?string $request_url = null, ?string $destination_url = null, array $written = array() ): ?array {
		$source = UrlParser::parse( $source_url );
		if ( ! is_array( $source ) || empty( $source['host'] ) || ! is_dir( $output_dir ) || ! wp_is_writable( $output_dir ) ) {
			throw new RenderException( 'invalid_asset_target', 'Asset collection received an invalid source URL or output directory.' );
		}

		$item      = $queue->pending[ $queue->next++ ];
		$asset_url = $item['url'];
		$optional  = $item['optional'];
		$asset     = $this->resolve_local_url( $asset_url, $source );
		if ( null === $asset ) {
			return null;
		}
		$outcome = $queue->processed[ $asset_url ] ?? null;
		// Named by URL path until a safe file path exists, so an unsafe one can still be reported.
		$relative_path = ltrim( $asset['path'], '/' );
		// A later page naming a file that failed is reported with it, without asking the server again.
		if ( null !== $outcome && ( AssetQueue::UNAVAILABLE !== $outcome || $optional ) ) {
			return '' === $outcome || AssetQueue::UNAVAILABLE === $outcome ? null : $this->failure( $outcome, $relative_path, $item );
		}
		$queue->processed[ $asset_url ] = '';

		try {
			$relative_path = $this->get_safe_relative_path( $asset, $source );
			if ( isset( $queue->copied[ $relative_path ] ) || ( $optional && isset( $queue->unavailable[ $relative_path ] ) ) ) {
				return null;
			}
			$destination  = trailingslashit( $output_dir ) . $relative_path;
			$newly_copied = ! isset( $written[ $relative_path ] );
			if ( $newly_copied ) {
				$this->copy_asset( $asset, $source, $request_url, $output_dir, $relative_path );
			}
			if ( $newly_copied && str_ends_with( strtolower( $relative_path ), '.css' ) ) {
				$this->process_stylesheet( $destination, $asset, $source, $queue, $item['page'], $destination_url );
			}
			if ( str_ends_with( strtolower( $relative_path ), '.webmanifest' ) ) {
				// The manifest is a local asset fetched from the same-site endpoint above.
				$manifest_json = SourceFilesystem::read_file( $destination );
				$this->enqueue( $queue, ( new WebManifestReferenceExtractor() )->extract( $manifest_json ), $this->get_absolute_url( $asset, $source ), false, $item['page'] );
			}
		} catch ( RenderException $exception ) {
			if ( $optional ) {
				// Code text can hold templates or stale URLs that no visitor loads; the caller warns instead of failing.
				$queue->processed[ $asset_url ] = AssetQueue::UNAVAILABLE;
				$known                          = isset( $queue->unavailable[ $relative_path ] );

				$queue->unavailable[ $relative_path ] = true;

				return $known ? null : $this->failure( $exception->get_error_code(), $relative_path, $item );
			}
			$queue->processed[ $asset_url ] = $exception->get_error_code();

			return $this->failure( $exception->get_error_code(), $relative_path, $item );
		}
		$queue->copied[ $relative_path ] = true;

		return null;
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
		$queue = new AssetQueue();
		$this->enqueue_xml( $queue, $xml, $reference_base ?? $source_url, '' );

		return $this->copy_all( $queue, $source_url, $output_dir, $request_url, $destination_url );
	}

	/**
	 * Copies everything a queue holds, stopping at the first required asset that fails.
	 *
	 * @param AssetQueue  $queue           Queue to drain.
	 * @param string      $source_url      WordPress site URL.
	 * @param string      $output_dir      Existing output directory.
	 * @param string|null $request_url     Optional reachable HTTP endpoint for the WordPress site.
	 * @param string|null $destination_url Published URL used to rewrite copied stylesheet URLs.
	 * @return string[] Relative output paths of copied assets.
	 * @throws RenderException When a required local asset cannot be retrieved or has an unsafe path.
	 */
	private function copy_all( AssetQueue $queue, string $source_url, string $output_dir, ?string $request_url, ?string $destination_url ): array {
		while ( $queue->has_pending() ) {
			$failure = $this->copy_next( $queue, $source_url, $output_dir, $request_url, $destination_url );
			if ( null !== $failure && ! $failure['optional'] ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text CLI diagnostic built from a stable code and a local path.
				throw new RenderException( $failure['code'], 'A required local asset could not be copied: ' . $failure['target'] );
			}
		}

		return array_keys( $queue->copied );
	}

	/**
	 * Describes a reference that could not be copied.
	 *
	 * @param string                                           $code   Stable failure code.
	 * @param string                                           $target Path of the file.
	 * @param array{url: string, optional: bool, page: string} $item   Queue entry that failed.
	 * @return array{code: string, target: string, page: string, optional: bool} Failure.
	 */
	private function failure( string $code, string $target, array $item ): array {
		return array(
			'code'     => $code,
			'target'   => $target,
			'page'     => $item['page'],
			'optional' => $item['optional'],
		);
	}

	/**
	 * Discovers nested stylesheet resources and rewrites source URLs in the copied CSS.
	 *
	 * @param string               $destination      Staged stylesheet path.
	 * @param array<string, mixed> $asset            Parsed stylesheet URL.
	 * @param array<string, mixed> $source           Parsed WordPress site URL.
	 * @param AssetQueue           $queue            Queue the stylesheet's references are added to.
	 * @param string               $page             Output path of the page that needs the stylesheet.
	 * @param string|null          $destination_url  Published site URL.
	 * @throws RenderException When the stylesheet's URLs cannot be rewritten.
	 * @throws \Staticberg\Source\SourceException When the staged output cannot be read or written.
	 */
	private function process_stylesheet( string $destination, array $asset, array $source, AssetQueue $queue, string $page, ?string $destination_url ): void {
		// The stylesheet was fetched into the private build staging directory above.
		$css = SourceFilesystem::read_file( $destination );

		$this->enqueue( $queue, ( new CssReferenceExtractor() )->extract( $css ), $this->get_absolute_url( $asset, $source ), false, $page );

		if ( null !== $destination_url ) {
			SourceFilesystem::write_file( $destination, UrlRewriter::get_instance()->rewrite_css( $css, home_url( '/' ), $destination_url ) );
		}
	}

	/**
	 * Resolves references and queues the ones that can be fetched.
	 *
	 * @param AssetQueue $queue      Queue to add to.
	 * @param string[]   $references References as written in the page or file.
	 * @param string     $base       URL of the page or file that contains them; relative references resolve against it.
	 * @param bool       $optional   Whether failing to copy them is only worth a warning.
	 * @param string     $page       Output path of the page that needs them.
	 */
	private function enqueue( AssetQueue $queue, array $references, string $base, bool $optional, string $page ): void {
		foreach ( $references as $reference ) {
			$resolved = $this->resolve_reference_url( (string) $reference, $base );
			if ( null !== $resolved ) {
				$queue->add( $resolved, $optional, $page );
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
