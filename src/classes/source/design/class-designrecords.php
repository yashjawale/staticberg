<?php
/**
 * Knows which post types hold design data, and which of their records WordPress made by itself.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Describes the design records stored in the database.
 */
final class DesignRecords {
	/**
	 * Markup of the navigation menu WordPress creates by itself: a list of all pages.
	 */
	private const DEFAULT_NAVIGATION = '<!-- wp:page-list /-->';

	/**
	 * Post types that hold design data, with a plural description for diagnostics.
	 *
	 * Import counts all of them as content that makes a site non-empty.
	 *
	 * @return array<string, string> Post type => description.
	 */
	public static function post_types(): array {
		return array(
			'wp_template'      => __( 'customized templates', 'staticberg' ),
			'wp_template_part' => __( 'customized template parts', 'staticberg' ),
			'wp_global_styles' => __( 'customized global styles', 'staticberg' ),
			'wp_navigation'    => __( 'navigation menus', 'staticberg' ),
			'wp_block'         => __( 'patterns', 'staticberg' ),
			'wp_font_family'   => __( 'Font Library fonts', 'staticberg' ),
		);
	}

	/**
	 * Recognizes a record WordPress created by itself, holding nothing a user chose, so it can be left out of source.
	 *
	 * WordPress creates both on demand: a navigation menu the first time a block theme renders a menu with none assigned,
	 * and an empty global styles record before anything is customized.
	 *
	 * @param \WP_Post $post Any post.
	 * @return bool Whether ignoring the record loses nothing.
	 */
	public static function is_automatic( \WP_Post $post ): bool {
		if ( 'wp_navigation' === $post->post_type ) {
			return self::DEFAULT_NAVIGATION === trim( $post->post_content );
		}
		if ( 'wp_global_styles' !== $post->post_type ) {
			return false;
		}
		$data = json_decode( $post->post_content, true );

		return is_array( $data ) && array() === array_diff_key( $data, array_flip( array( 'version', 'isGlobalStylesUserThemeJSON' ) ) );
	}
}
