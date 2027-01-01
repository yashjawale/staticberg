<?php
/**
 * Names the post types and taxonomies whose content a static build shows.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Posts, pages, categories, tags, and every public custom post type and taxonomy that has pages of its own.
 *
 * Plugins and themes register the custom ones, including the Markdown documentation type; Staticberg only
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

	/**
	 * Lists every taxonomy whose terms have archive pages.
	 *
	 * Categories, tags, and the public custom taxonomies of exported post types. A taxonomy of other content,
	 * such as media folders, would give archives that list nothing on the static site.
	 *
	 * @return list<string> Taxonomy names.
	 */
	public static function taxonomies(): array {
		$taxonomies = get_taxonomies(
			array(
				'public'   => true,
				'_builtin' => false,
			),
			'objects'
		);
		$types      = self::all();
		$custom     = array_filter(
			$taxonomies,
			static fn( \WP_Taxonomy $taxonomy ): bool => is_taxonomy_viewable( $taxonomy ) && array() !== array_intersect( (array) $taxonomy->object_type, $types )
		);

		return array_merge( array( 'category', 'post_tag' ), array_keys( $custom ) );
	}
}
