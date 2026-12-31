<?php
/**
 * Names the post types whose content a static build shows.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Posts, pages, and every public custom post type that has pages of its own.
 *
 * Plugins and themes register the custom types, including the Markdown documentation type; Staticberg only
 * renders what WordPress serves for them.
 */
final class PublicPostTypes {
	/**
	 * Lists the custom post types with public pages.
	 *
	 * The same test as core's sitemaps: public, and reachable by an address.
	 *
	 * @return list<string> Post type names.
	 */
	public static function custom(): array {
		$types = get_post_types(
			array(
				'public'   => true,
				'_builtin' => false,
			)
		);

		return array_values( array_filter( $types, 'is_post_type_viewable' ) );
	}

	/**
	 * Lists every post type whose items are exported as pages.
	 *
	 * @return list<string> Post type names.
	 */
	public static function all(): array {
		return array_merge( array( 'page', 'post' ), self::custom() );
	}
}
