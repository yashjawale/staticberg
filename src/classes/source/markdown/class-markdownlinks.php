<?php
/**
 * Resolves the link and image targets written in Markdown.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Decides what a Markdown target points at, using only the files known to be in source.
 *
 * Targets follow the rules Git hosts apply, so a document reads the same on GitHub and on the built
 * site: relative paths start at the document's folder and `/` paths at the repository root.
 */
final class MarkdownLinks {
	/**
	 * A target that is written to the page unchanged: another server, a mail address, or an anchor.
	 *
	 * @var string
	 */
	public const UNCHANGED = 'unchanged';

	/**
	 * Another Markdown document in source.
	 *
	 * @var string
	 */
	public const DOCUMENT = 'document';

	/**
	 * A local image in source.
	 *
	 * @var string
	 */
	public const IMAGE = 'image';

	/**
	 * A root-relative path on the published site, such as a link to a page that is not Markdown.
	 *
	 * @var string
	 */
	public const SITE = 'site';

	/**
	 * Creates a resolver.
	 *
	 * @param array<string, mixed> $documents Documents in source, keyed by source path.
	 * @param array<string, mixed> $images    Local images in source, keyed by source path.
	 */
	public function __construct(
		private readonly array $documents,
		private readonly array $images
	) {}

	/**
	 * Resolves one target.
	 *
	 * @param string $target   Destination as CommonMark reports it, percent-encoded.
	 * @param bool   $is_image Whether it is the source of an image.
	 * @param string $file     Source path of the document that holds it.
	 * @return array{type: string, value: string, suffix: string} One of the type constants; the source path, site path, or unchanged target; and any query and fragment.
	 * @throws SourceException With code `unsupported_feature` or `missing_reference`.
	 */
	public function resolve( string $target, bool $is_image, string $file ): array {
		if ( preg_match( '#\A(?:[a-z][a-z0-9+.-]*:|//)#i', $target ) ) {
			// Anything else, such as javascript: or data:, could run code or embed content that cannot be checked.
			$allowed = $is_image ? '#\A(?:https?:|//)#i' : '#\A(?:https?:|mailto:|tel:|//)#i';
			if ( ! preg_match( $allowed, $target ) ) {
				throw $this->unsupported( $file, $target, __( 'Only http, https, mailto, and tel links, and http or https images, are allowed.', 'staticberg' ) );
			}

			return $this->result( self::UNCHANGED, $target );
		}

		$length = strcspn( $target, '?#' );
		$path   = rawurldecode( substr( $target, 0, $length ) );
		$suffix = substr( $target, $length );
		if ( '' === $path ) {
			if ( $is_image ) {
				throw $this->unsupported( $file, $target, __( 'An image needs a file path or a web address.', 'staticberg' ) );
			}

			return $this->result( self::UNCHANGED, $target );
		}

		$resolved = $this->join( $path, $file, $target );
		if ( ! $is_image && str_ends_with( $resolved, '.md' ) ) {
			if ( ! isset( $this->documents[ $resolved ] ) ) {
				throw $this->missing( $file, sprintf( /* translators: %s: link target. */ __( 'The link "%s" does not name a Markdown document in a configured section.', 'staticberg' ), $target ) );
			}

			return $this->result( self::DOCUMENT, $resolved, $suffix );
		}
		if ( isset( $this->images[ $resolved ] ) ) {
			return $this->result( self::IMAGE, $resolved, $suffix );
		}
		if ( $is_image ) {
			throw $this->missing( $file, sprintf( /* translators: %s: image path. */ __( 'The image "%s" was not found. Images must be PNG, JPEG, GIF, WebP, or AVIF files in public/images/ or a section folder.', 'staticberg' ), $target ) );
		}
		if ( str_starts_with( $path, '/' ) ) {
			// Kept as a site path; the build's output check reports it if nothing is published there.
			return $this->result( self::SITE, $path, $suffix );
		}

		throw $this->unsupported( $file, $target, __( 'Link to another document by its .md file, or use a path starting with "/" for a page on the site. Other local files are not published.', 'staticberg' ) );
	}

	/**
	 * Turns a target into a path from the repository root.
	 *
	 * @param string $path   Decoded path of the target.
	 * @param string $file   Source path of the document that holds it.
	 * @param string $target Original target, for diagnostics.
	 * @return string Path without `.` and `..` segments.
	 * @throws SourceException With code `missing_reference` when the path leaves the repository.
	 */
	private function join( string $path, string $file, string $target ): string {
		$segments = str_starts_with( $path, '/' ) ? array() : array_slice( explode( '/', $file ), 0, -1 );
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '..' === $segment ) {
				if ( null === array_pop( $segments ) ) {
					throw $this->missing( $file, sprintf( /* translators: %s: link target. */ __( 'The path "%s" leaves the source folder.', 'staticberg' ), $target ) );
				}
			} elseif ( '' !== $segment && '.' !== $segment ) {
				$segments[] = $segment;
			}
		}

		return implode( '/', $segments );
	}

	/**
	 * Builds a resolution.
	 *
	 * @param string $type   One of the type constants.
	 * @param string $value  Resolved value.
	 * @param string $suffix Query and fragment to keep.
	 * @return array{type: string, value: string, suffix: string}
	 */
	private function result( string $type, string $value, string $suffix = '' ): array {
		return array(
			'type'   => $type,
			'value'  => $value,
			'suffix' => $suffix,
		);
	}

	/**
	 * Builds an unsupported-target failure.
	 *
	 * @param string $file    Affected source path.
	 * @param string $target  Target as written.
	 * @param string $message Explanation.
	 * @return SourceException
	 */
	private function unsupported( string $file, string $target, string $message ): SourceException {
		return SourceException::create( 'unsupported_feature', '"' . $target . '": ' . $message, $file );
	}

	/**
	 * Builds a missing-reference failure.
	 *
	 * @param string $file    Affected source path.
	 * @param string $message Explanation.
	 * @return SourceException
	 */
	private function missing( string $file, string $message ): SourceException {
		return SourceException::create( 'missing_reference', $message, $file );
	}
}
