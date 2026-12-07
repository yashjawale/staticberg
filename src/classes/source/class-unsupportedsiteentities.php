<?php
/**
 * Detects site entities that source cannot preserve yet.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Lists design entities stored in the database. Export fails, rather than silently dropping them, until a later milestone carries them.
 */
final class UnsupportedSiteEntities {
	/**
	 * Markup of the navigation menu WordPress creates by itself: a list of all pages.
	 */
	private const DEFAULT_NAVIGATION = '<!-- wp:page-list /-->';

	/**
	 * Post types that hold design data, with a plural description for diagnostics.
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
	 * Finds unsupported entities in the current site.
	 *
	 * @return string[] One plain-text line per kind of entity found; empty when the site is fully supported.
	 */
	public function find(): array {
		$problems = array();
		foreach ( self::post_types() as $post_type => $description ) {
			$names = array();
			foreach ( get_posts(
				array(
					'post_type'   => $post_type,
					'post_status' => 'publish',
					'numberposts' => -1,
					'orderby'     => 'ID',
					'order'       => 'ASC',
				)
			) as $post ) {
				if ( ! self::is_automatic( $post ) ) {
					$names[] = rawurldecode( $post->post_name );
				}
			}
			if ( array() !== $names ) {
				$problems[] = sprintf(
					/* translators: 1: kind of entity such as "patterns", 2: comma-separated names. */
					__( 'The site has %1$s (%2$s).', 'staticberg' ),
					$description,
					implode( ', ', $names )
				);
			}
		}

		foreach ( array(
			'site_logo' => __( 'a site logo', 'staticberg' ),
			'site_icon' => __( 'a site icon', 'staticberg' ),
		) as $option => $description ) {
			if ( (int) get_option( $option ) > 0 ) {
				/* translators: %s: "a site logo" or "a site icon". */
				$problems[] = sprintf( __( 'The site has %s.', 'staticberg' ), $description );
			}
		}

		return $problems;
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
