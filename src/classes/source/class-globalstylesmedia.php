<?php
/**
 * Converts media references inside global styles between WordPress and portable source.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Finds and rewrites the attachment IDs that global styles keep next to an image URL.
 *
 * Block markup holds IDs in comment attributes, which {@see MediaReferences} handles. Global styles
 * are JSON instead, where a background image looks like `{"id": 12, "url": "https://site/wp-content/uploads/a.png"}`.
 * The URLs are plain strings and convert as text, so this class only covers the IDs.
 */
final class GlobalStylesMedia {
	/**
	 * Lists the attachment IDs that sit next to an uploads URL.
	 *
	 * @param mixed  $node        Decoded global styles.
	 * @param string $uploads_url Uploads base URL.
	 * @return int[] Unique attachment IDs in document order.
	 */
	public static function find_ids( mixed $node, string $uploads_url ): array {
		$ids = array();
		self::remap(
			$node,
			static function ( int|string $id, string $url ) use ( &$ids, $uploads_url ): int|string {
				if ( is_int( $id ) && array() !== MediaReferences::find_upload_paths( '"' . $url . '"', $uploads_url ) ) {
					$ids[ $id ] = $id;
				}
				return $id;
			}
		);

		return array_values( $ids );
	}

	/**
	 * Rewrites each `id` that sits next to a `url`, in a copy of the data.
	 *
	 * @param mixed    $node   Decoded global styles; objects are `stdClass`.
	 * @param \Closure $mapper Receives the `id` and the sibling URL; returns the replacement `id`.
	 * @return mixed The rewritten copy.
	 */
	public static function remap( mixed $node, \Closure $mapper ): mixed {
		if ( is_array( $node ) ) {
			return array_map( static fn( mixed $item ): mixed => self::remap( $item, $mapper ), $node );
		}
		if ( ! $node instanceof \stdClass ) {
			return $node;
		}

		$copy = new \stdClass();
		foreach ( get_object_vars( $node ) as $key => $value ) {
			$copy->{ (string) $key} = self::remap( $value, $mapper );
		}
		if ( isset( $copy->id, $copy->url ) && is_string( $copy->url ) && ( is_int( $copy->id ) || is_string( $copy->id ) ) ) {
			$copy->id = $mapper( $copy->id, $copy->url );
		}

		return $copy;
	}
}
