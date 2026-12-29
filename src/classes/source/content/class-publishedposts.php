<?php
/**
 * Finds the records an export reads.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Lists published posts of any type in a stable order, so exports of the same site are the same.
 */
final class PublishedPosts {
	/**
	 * Lists the published records of a post type.
	 *
	 * @param string               $post_type Post type.
	 * @param array<string, mixed> $arguments Further arguments for get_posts().
	 * @return \WP_Post[] Records in ID order.
	 */
	public static function find( string $post_type, array $arguments = array() ): array {
		return get_posts(
			$arguments + array(
				'post_type'   => $post_type,
				'post_status' => 'publish',
				'numberposts' => -1,
				'orderby'     => 'ID',
				'order'       => 'ASC',
			)
		);
	}
}
