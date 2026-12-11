<?php
/**
 * Converts media references in block markup between WordPress and portable source.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Replaces attachment IDs and upload URLs with portable media paths, and back.
 *
 * Exported markup never contains database IDs or the authoring site's upload URL. A media
 * reference is the file's path under `public/media/`, written in three places:
 *
 * - URLs: `src="public/media/2026/10/photo.jpg"` replaces `src="https://site/wp-content/uploads/2026/10/photo.jpg"`.
 * - Block attributes: `{"id":"public/media/2026/10/photo.jpg"}` replaces `{"id":123}`.
 * - Image classes: `wp-image-public/media/2026/10/photo.jpg` replaces `wp-image-123`.
 * - Galleries from before WordPress 5.9, which list their images in the `core/gallery` `ids` attribute and in a
 *   `data-id` on each image: `{"ids":["public/media/2026/10/photo.jpg"]}` and `data-id="public/media/2026/10/photo.jpg"`.
 *
 * Only quoted or parenthesized values are rewritten, so visible text that mentions a URL is left alone.
 * Edits are text substitutions, never a parse and re-serialize, so unrelated markup is preserved exactly. Block
 * attributes are rewritten by {@see BlockComments::rewrite()}, which re-encodes only the attribute that holds a converted
 * value, as WordPress encodes it (see {@see BlockAttributes}).
 */
final class MediaReferences {
	/**
	 * Source directory that holds uploaded files, and the prefix of every portable media path.
	 *
	 * @var string
	 */
	public const PREFIX = 'public/media/';

	/**
	 * Blocks whose comment attributes hold an attachment ID, mapped to that attribute's name.
	 *
	 * @var array<string, string>
	 */
	private const ID_ATTRIBUTES = array(
		'core/image'      => 'id',
		'core/cover'      => 'id',
		'core/video'      => 'id',
		'core/audio'      => 'id',
		'core/file'       => 'id',
		'core/media-text' => 'mediaId',
	);

	/**
	 * Characters a media path may contain inside a URL value; it stops at quotes, parentheses, whitespace, queries, and fragments.
	 *
	 * @var string
	 */
	private const PATH_CHARACTERS = '[^"\'()\s<>\\\\?\#]+';

	/**
	 * Finds attachment IDs referenced by block attributes and `wp-image-<ID>` classes.
	 *
	 * @param string $content Block markup.
	 * @return int[] Unique attachment IDs in ascending order.
	 */
	public static function find_ids( string $content ): array {
		$ids = array();
		foreach ( BlockComments::find( $content ) as $block ) {
			foreach ( self::locations( $block['name'], $block['attributes'] ) as $location ) {
				if ( is_int( $location['value'] ) ) {
					$ids[] = $location['value'];
				}
			}
		}
		if ( preg_match_all( '/\bwp-image-(\d+)\b/', $content, $classes ) ) {
			$ids = array_merge( $ids, array_map( 'intval', $classes[1] ) );
		}
		$ids = array_values( array_unique( $ids ) );
		sort( $ids );

		return $ids;
	}

	/**
	 * Finds upload URLs and returns each file's path relative to the uploads directory.
	 *
	 * @param string $content     Block markup.
	 * @param string $uploads_url Uploads base URL, such as `https://site/wp-content/uploads`.
	 * @return string[] Unique relative paths such as `2026/10/photo-1024x683.jpg`.
	 */
	public static function find_upload_paths( string $content, string $uploads_url ): array {
		preg_match_all( self::upload_url_pattern( $uploads_url ), $content, $matches );

		return array_values( array_unique( $matches[1] ) );
	}

	/**
	 * Replaces attachment IDs and upload URLs with portable media paths.
	 *
	 * IDs missing from the map are left unchanged, so callers resolve every {@see self::find_ids()} result first.
	 *
	 * @param string                $content      Block markup.
	 * @param string                $uploads_url  Uploads base URL.
	 * @param array<int, string>    $paths_by_id  Portable media path (with prefix) of the attachment's main file, by attachment ID.
	 * @param array<string, string> $renamed    Upload paths that must be written under another name, both relative to the uploads directory.
	 * @return string Portable block markup.
	 */
	public static function to_portable( string $content, string $uploads_url, array $paths_by_id, array $renamed = array() ): string {
		$content = BlockComments::rewrite(
			$content,
			static fn( string $name, array $attributes ): array => self::locations( $name, $attributes ),
			static fn( ?string $kind, mixed $id ): ?string => is_int( $id ) ? ( $paths_by_id[ $id ] ?? null ) : null
		);
		// Before the classes change: a gallery image's `data-id` is recognized by matching its `wp-image-<ID>` class.
		$content = preg_replace_callback(
			'/<img\b[^>]*>/i',
			static function ( array $tag ) use ( $paths_by_id ): string {
				if ( 1 !== preg_match( '/\bwp-image-(\d+)\b/', $tag[0], $class ) || ! isset( $paths_by_id[ (int) $class[1] ] ) ) {
					return $tag[0];
				}

				return (string) preg_replace_callback(
					'/\bdata-id=(["\'])' . $class[1] . '\1/',
					static fn( array $found ): string => 'data-id=' . $found[1] . $paths_by_id[ (int) $class[1] ] . $found[1],
					$tag[0]
				);
			},
			(string) $content
		);
		$content = preg_replace_callback(
			'/\bwp-image-(\d+)\b/',
			static fn( array $found ): string => isset( $paths_by_id[ (int) $found[1] ] ) ? 'wp-image-' . $paths_by_id[ (int) $found[1] ] : $found[0],
			(string) $content
		);

		return (string) preg_replace_callback(
			self::upload_url_pattern( $uploads_url ),
			static fn( array $found ): string => self::PREFIX . ( $renamed[ $found[1] ] ?? $found[1] ),
			(string) $content
		);
	}

	/**
	 * Finds attachment references written as portable media paths in block attributes and image classes.
	 *
	 * @param string $content Portable block markup.
	 * @return string[] Unique portable media paths, each of which must be an exact source file.
	 */
	public static function find_portable_ids( string $content ): array {
		$prefix = preg_quote( self::PREFIX, '#' );
		// Block attributes are read as JSON below, which decodes escapes; this finds the same form in design JSON such as global styles.
		preg_match_all( '#"(?:id|mediaId)"\s*:\s*"(' . $prefix . '[^"]+)"#', (string) preg_replace( BlockComments::DELIMITER, '', $content ), $json_ids );
		preg_match_all( '#\bwp-image-(' . $prefix . '[^\s"\'<>]+)#', $content, $classes );
		preg_match_all( '#\bdata-id=["\'](' . $prefix . '[^"\']+)["\']#', $content, $data_ids );
		$block_paths = array();
		foreach ( BlockComments::find( $content ) as $block ) {
			foreach ( self::locations( $block['name'], $block['attributes'] ) as $location ) {
				if ( is_string( $location['value'] ) && str_starts_with( $location['value'], self::PREFIX ) ) {
					$block_paths[] = $location['value'];
				}
			}
		}

		return array_values( array_unique( array_merge( $json_ids[1], $classes[1], $data_ids[1], $block_paths ) ) );
	}

	/**
	 * Finds URL values written as portable media paths.
	 *
	 * @param string $content Portable block markup.
	 * @return string[] Unique portable media paths. A path may name a generated size such as `photo-1024x683.jpg`.
	 */
	public static function find_portable_urls( string $content ): array {
		preg_match_all( '#(?<=["\'(])(' . preg_quote( self::PREFIX, '#' ) . self::PATH_CHARACTERS . ')#', $content, $matches );

		return array_values( array_unique( $matches[1] ) );
	}

	/**
	 * Lists the files that can satisfy a URL: the file itself and, for a generated size, its main file.
	 *
	 * Source stores only each attachment's main file; WordPress regenerates sizes such as
	 * `photo-1024x683.jpg` on import, so a size URL is satisfied by its main file.
	 *
	 * @param string $path Media path, with or without the `public/media/` prefix.
	 * @return string[] The path itself, then the main file's path when the path names a generated size.
	 */
	public static function main_file_candidates( string $path ): array {
		return array_values( array_unique( array( $path, (string) preg_replace( '/-\d+x\d+(\.[A-Za-z0-9]+)$/', '$1', $path ) ) ) );
	}

	/**
	 * Replaces portable media paths with attachment IDs and upload URLs.
	 *
	 * @param string             $content     Portable block markup.
	 * @param string             $uploads_url Uploads base URL of the importing site.
	 * @param array<string, int> $ids_by_path Attachment ID by portable media path (with prefix).
	 * @return string Block markup for the importing site.
	 */
	public static function to_wordpress( string $content, string $uploads_url, array $ids_by_path ): string {
		$prefix = preg_quote( self::PREFIX, '#' );
		// Block attributes are read as JSON, so a path the exporter wrote with escapes (`\u0026` for `&`) still matches.
		$content = BlockComments::rewrite(
			$content,
			static fn( string $name, array $attributes ): array => self::locations( $name, $attributes ),
			static fn( ?string $kind, mixed $path ): ?int => is_string( $path ) ? ( $ids_by_path[ $path ] ?? null ) : null
		);
		// Design JSON such as global styles is not block markup but carries the same `"id": "public/media/…"` form.
		$content = preg_replace_callback(
			'#"(id|mediaId)"\s*:\s*"(' . $prefix . '[^"]+)"#',
			static fn( array $found ): string => isset( $ids_by_path[ $found[2] ] ) ? '"' . $found[1] . '":' . $ids_by_path[ $found[2] ] : $found[0],
			(string) $content
		);
		$content = preg_replace_callback(
			'#\bwp-image-(' . $prefix . '[^\s"\'<>]+)#',
			static fn( array $found ): string => isset( $ids_by_path[ $found[1] ] ) ? 'wp-image-' . $ids_by_path[ $found[1] ] : $found[0],
			(string) $content
		);
		$content = preg_replace_callback(
			'#\bdata-id=(["\'])(' . $prefix . '[^"\']+)\1#',
			static fn( array $found ): string => isset( $ids_by_path[ $found[2] ] ) ? 'data-id=' . $found[1] . $ids_by_path[ $found[2] ] . $found[1] : $found[0],
			(string) $content
		);
		return (string) preg_replace_callback(
			'#(?<=["\'(])' . $prefix . '#',
			static fn(): string => rtrim( $uploads_url, '/' ) . '/',
			(string) $content
		);
	}

	/**
	 * Lists where a block's attributes hold a media reference: an attachment ID, or a portable path in source.
	 *
	 * @param string               $name       Qualified block name.
	 * @param array<string, mixed> $attributes Decoded block attributes.
	 * @return array<int, array{path: array<int, string|int>, value: mixed}> Where each value is (the attribute and, for a gallery, the list index) and the value itself.
	 */
	private static function locations( string $name, array $attributes ): array {
		$key = self::ID_ATTRIBUTES[ $name ] ?? null;
		if ( null !== $key && array_key_exists( $key, $attributes ) ) {
			return array(
				array(
					'path'  => array( $key ),
					'value' => $attributes[ $key ],
				),
			);
		}

		// Galleries from before WordPress 5.9 list their attachments in `ids`.
		$locations = array();
		if ( 'core/gallery' === $name && is_array( $attributes['ids'] ?? null ) ) {
			foreach ( $attributes['ids'] as $index => $id ) {
				$locations[] = array(
					'path'  => array( 'ids', $index ),
					'value' => $id,
				);
			}
		}

		return $locations;
	}

	/**
	 * Builds the pattern for upload URLs inside quoted or parenthesized values.
	 *
	 * @param string $uploads_url Uploads base URL.
	 * @return string PCRE pattern whose first group is the path relative to the uploads directory.
	 */
	private static function upload_url_pattern( string $uploads_url ): string {
		// Ignore the scheme so content authored over http still matches an https site.
		$location = rtrim( (string) preg_replace( '#^https?:#i', '', $uploads_url ), '/' );

		return '#(?<=["\'(])(?:https?:)?' . preg_quote( $location, '#' ) . '/(' . self::PATH_CHARACTERS . ')#i';
	}
}
