<?php
/**
 * Rewrites stable media tokens in portable Gutenberg markup.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

/**
 * Converts references between source UUID tokens and mapped WordPress attachment URLs.
 */
final class PortableMediaReferences {
	private const TOKEN_PATTERN = '#staticberg-media://([0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12})#i';
	/**
	 * Cached fallback mapping for generated image-size URLs.
	 *
	 * @var array<string, int>|null
	 */
	private static ?array $attachment_url_map = null;

	/**
	 * Verifies every inline source token resolves to a declared media entity.
	 *
	 * @param string              $content Gutenberg markup.
	 * @param array<string, true> $media_ids Declared portable media identifiers.
	 * @throws \InvalidArgumentException When a token is malformed or dangling.
	 */
	public function validate( string $content, array $media_ids ): void {
		preg_match_all( '#staticberg-media://([^\s"\'<>),;]+)#i', $content, $matches );
		foreach ( $matches[1] as $portable_id ) {
			if ( ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $portable_id ) || ! isset( $media_ids[ $portable_id ] ) ) {
				throw new \InvalidArgumentException( 'Gutenberg markup contains an invalid or undeclared portable media reference.' );
			}
		}
	}

	/**
	 * Rewrites portable media tokens to their mapped attachment URLs.
	 *
	 * @param string             $content Gutenberg markup.
	 * @param array<string, int> $media_map Portable IDs to attachment IDs.
	 * @return string WordPress-local markup.
	 * @throws \InvalidArgumentException When a token has no attachment mapping.
	 */
	public function to_wordpress( string $content, array $media_map ): string {
		return (string) preg_replace_callback(
			self::TOKEN_PATTERN,
			static function ( array $matched ) use ( $media_map ): string {
				if ( ! isset( $media_map[ $matched[1] ] ) ) {
					throw new \InvalidArgumentException( 'A portable inline media reference has no WordPress attachment mapping.' );
				}
				$url = wp_get_attachment_url( $media_map[ $matched[1] ] );
				if ( ! is_string( $url ) || '' === $url ) {
					throw new \InvalidArgumentException( 'A portable inline media attachment has no public URL.' );
				}
				return $url;
			},
			$content
		);
	}

	/**
	 * Rewrites mapped attachment URLs in WordPress markup to stable source tokens.
	 *
	 * @param string $content Gutenberg markup.
	 * @return string Portable markup.
	 */
	public function to_portable( string $content ): string {
		$attachments = get_posts(
			array(
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'posts_per_page'         => -1,
				'fields'                 => 'ids',
				'update_post_meta_cache' => true,
				'no_found_rows'          => true,
				'meta_key'               => '_staticberg_source_media_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Only explicitly mapped source attachments participate in portable URL rewriting.
				'meta_compare'           => 'EXISTS',
			)
		);
		foreach ( $attachments as $attachment_id ) {
			$portable_id = get_post_meta( $attachment_id, '_staticberg_source_media_id', true );
			if ( ! is_string( $portable_id ) || ! wp_is_uuid( $portable_id, 4 ) ) {
				continue;
			}
			foreach ( $this->attachment_urls( (int) $attachment_id ) as $url ) {
				$content = str_replace( array( $url, str_replace( '/', '\/', $url ) ), 'staticberg-media://' . $portable_id, $content );
			}
		}
		return $content;
	}

	/**
	 * Checks whether markup references an attachment's original or generated image URL.
	 *
	 * @param string $content Markup, CSS, or serialized block data.
	 * @param int    $attachment_id WordPress attachment ID.
	 * @return bool Whether any known URL is referenced.
	 */
	public function references_attachment( string $content, int $attachment_id ): bool {
		foreach ( $this->attachment_urls( $attachment_id ) as $url ) {
			if ( str_contains( $content, $url ) || str_contains( $content, str_replace( '/', '\/', $url ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Finds attachment IDs whose known URLs occur in markup without comparing every upload to every record.
	 *
	 * @param string $content Markup, CSS, or serialized block data.
	 * @return list<int> Referenced WordPress attachment IDs.
	 */
	public function referenced_attachment_ids( string $content ): array {
		$markup = str_replace( '\\/', '/', $content );
		preg_match_all( "~(?:(?:https?:)?//)[^\\s\"'<>),;]+~i", $markup, $matches );
		$referenced = array();
		$unresolved = array();
		foreach ( $matches[0] as $url ) {
			$attachment_id = attachment_url_to_postid( $url );
			if ( 0 === $attachment_id && preg_match( '~-\\d+x\\d+(?=\\.[^.]+$)~', $url ) ) {
				$attachment_id = attachment_url_to_postid( (string) preg_replace( '~-\\d+x\\d+(?=\\.[^.]+$)~', '', $url ) );
			}
			if ( 0 < $attachment_id ) {
				$referenced[ $attachment_id ] = true;
			} elseif ( str_starts_with( $url, trailingslashit( wp_upload_dir()['baseurl'] ) ) ) {
				$unresolved[] = $url;
			}
		}
		if ( array() !== $unresolved ) {
			$this->build_attachment_url_map();
			foreach ( $unresolved as $url ) {
				if ( isset( self::$attachment_url_map[ $url ] ) ) {
					$referenced[ self::$attachment_url_map[ $url ] ] = true;
				}
			}
		}
		return array_map( 'intval', array_keys( $referenced ) );
	}

	/** Builds the expensive generated-size URL fallback only for unresolved local upload URLs. */
	private function build_attachment_url_map(): void {
		if ( null !== self::$attachment_url_map ) {
			return;
		}
		self::$attachment_url_map = array();
		$attachments              = get_posts(
			array(
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'posts_per_page'         => -1,
				'fields'                 => 'ids',
				'update_post_meta_cache' => true,
				'update_post_term_cache' => false,
				'no_found_rows'          => true,
			)
		);
		foreach ( $attachments as $attachment_id ) {
			foreach ( $this->attachment_urls( (int) $attachment_id ) as $url ) {
				self::$attachment_url_map[ $url ] = (int) $attachment_id;
			}
		}
	}

	/**
	 * Returns the original and registered image-size URLs for one attachment.
	 *
	 * @param int $attachment_id WordPress attachment ID.
	 * @return list<string> Attachment URLs.
	 */
	private function attachment_urls( int $attachment_id ): array {
		$urls = array();
		$full = wp_get_attachment_url( $attachment_id );
		if ( is_string( $full ) && '' !== $full ) {
			$urls[] = $full;
		}
		$metadata = wp_get_attachment_metadata( $attachment_id );
		$uploads  = wp_upload_dir();
		if ( is_array( $metadata ) && isset( $metadata['file'] ) && is_array( $metadata['sizes'] ?? null ) ) {
			$directory = dirname( $metadata['file'] );
			foreach ( $metadata['sizes'] as $size ) {
				if ( ! isset( $size['file'] ) ) {
					continue;
				}
				$relative = '.' === $directory ? $size['file'] : $directory . '/' . $size['file'];
				$urls[]   = trailingslashit( $uploads['baseurl'] ) . ltrim( $relative, '/' );
			}
		}
		return array_values( array_unique( $urls ) );
	}
}
