<?php
/**
 * Records what a static build is made from, so later edits can be listed.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Source\SitePlugins;
use Staticberg\Source\SiteTheme;

use Staticberg\Source\DesignRecords;
use Staticberg\Source\DocsPostType;

/**
 * Fingerprints the public content, design, and settings of the site.
 *
 * Hashes rather than modification times, so saving something without changing it does not count, and so
 * theme files and options, which carry no time, are covered too. Changes made only by theme or plugin PHP
 * are not seen unless the theme's or plugin's version changes.
 */
final class SiteSnapshot {
	/** Records read at a time, to bound memory on large sites. */
	private const BATCH_SIZE = 200;

	/** Options whose value appears in, or shapes, the built site. */
	private const OPTIONS = array(
		SiteSearch::OPTION,
		'blogname',
		'blogdescription',
		'WPLANG',
		'timezone_string',
		'gmt_offset',
		'date_format',
		'time_format',
		'permalink_structure',
		'category_base',
		'tag_base',
		'posts_per_page',
		'posts_per_rss',
		'rss_use_excerpt',
		'blog_public',
		'show_on_front',
		'page_on_front',
		'page_for_posts',
		'site_logo',
		'site_icon',
	);

	/**
	 * Reads the current site.
	 *
	 * @return array<string, array{hash: string, kind: string, title: string, time: int}> Items by stable key.
	 */
	public function take(): array {
		$items = array();
		$this->add_posts( $items );
		$this->add_templates( $items );
		$this->add_terms( $items );

		$styles = wp_get_global_stylesheet() . wp_get_custom_css();
		$theme  = wp_get_theme();
		// A replaced theme can keep its version number. Left out otherwise, so other builds compare as before.
		$version  = array( $theme->get_stylesheet(), $theme->get( 'Version' ), $theme->get_template(), wp_get_theme( $theme->get_template() )->get( 'Version' ) );
		$replaced = ( new SiteTheme() )->replaced_package( $theme->get_stylesheet() );
		if ( '' !== $replaced ) {
			$version[] = $replaced;
		}
		$items += array(
			'styles'   => $this->item( $styles, 'styles', '' ),
			'theme'    => $this->item(
				$version,
				'theme',
				$theme->get( 'Name' )
			),
			'settings' => $this->item( array_map( 'get_option', self::OPTIONS ), 'settings', '' ),
			'plugins'  => $this->item( $this->plugin_versions(), 'plugins', '' ),
		);

		return $items;
	}

	/**
	 * Adds published content, menus, and synced patterns.
	 *
	 * @param array<string, array{hash: string, kind: string, title: string, time: int}> $items Items, appended to.
	 */
	private function add_posts( array &$items ): void {
		$types = array( 'post', 'page', DocsPostType::NAME, 'wp_navigation', 'wp_block' );
		$page  = 1;
		do {
			$posts = get_posts(
				array(
					'post_type'        => $types,
					'post_status'      => 'publish',
					'has_password'     => false,
					'posts_per_page'   => self::BATCH_SIZE,
					'paged'            => $page++,
					'orderby'          => 'ID',
					'order'            => 'ASC',
					'suppress_filters' => true,
				)
			);
			$found = count( $posts );
			foreach ( $posts as $post ) {
				// Rendering a block theme creates a default menu by itself; that is not an edit.
				if ( DesignRecords::is_automatic( $post ) ) {
					continue;
				}
				$items[ $post->post_type . ':' . $post->ID ] = $this->item(
					$this->fingerprint( $post ),
					$post->post_type,
					wp_specialchars_decode( $post->post_title, ENT_QUOTES ),
					(int) get_post_timestamp( $post, 'modified' )
				);
			}
		} while ( self::BATCH_SIZE === $found );
	}

	/**
	 * Lists what of a post can appear on the site.
	 *
	 * @param \WP_Post $post Published record.
	 * @return array<int, mixed> Values to hash.
	 */
	private function fingerprint( \WP_Post $post ): array {
		$image = (int) get_post_thumbnail_id( $post );
		$terms = array();
		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			$assigned = get_the_terms( $post, $taxonomy );
			$terms[]  = is_array( $assigned ) ? wp_list_pluck( $assigned, 'term_id' ) : array();
		}

		$values = array(
			$post->post_title,
			$post->post_content,
			$post->post_excerpt,
			$post->post_name,
			$post->post_date_gmt,
			$post->post_parent,
			$post->menu_order,
			get_the_author_meta( 'display_name', (int) $post->post_author ),
			get_page_template_slug( $post ),
			$image > 0 ? array( get_post_meta( $image, '_wp_attached_file', true ), get_post_meta( $image, '_wp_attachment_image_alt', true ) ) : null,
			$terms,
		);
		// Stickiness lives in an option rather than on the post. It is added only when set, so that
		// snapshots taken before it was recorded still match every other post.
		if ( 'post' === $post->post_type && is_sticky( $post->ID ) ) {
			$values[] = 'sticky';
		}

		return $values;
	}

	/**
	 * Adds templates and template parts, whether they come from the theme's files or were edited.
	 *
	 * @param array<string, array{hash: string, kind: string, title: string, time: int}> $items Items, appended to.
	 */
	private function add_templates( array &$items ): void {
		foreach ( array( 'wp_template', 'wp_template_part' ) as $type ) {
			foreach ( get_block_templates( array(), $type ) as $template ) {
				$items[ $type . ':' . $template->id ] = $this->item(
					array( $template->content, $template->title, $template->area ?? '' ),
					$type,
					wp_specialchars_decode( $template->title ? $template->title : $template->slug, ENT_QUOTES ),
					empty( $template->wp_id ) ? 0 : (int) get_post_timestamp( (int) $template->wp_id, 'modified' )
				);
			}
		}
	}

	/**
	 * Adds categories and tags, which have archive pages of their own.
	 *
	 * @param array<string, array{hash: string, kind: string, title: string, time: int}> $items Items, appended to.
	 */
	private function add_terms( array &$items ): void {
		$terms = get_terms(
			array(
				'taxonomy'   => array( 'category', 'post_tag' ),
				'hide_empty' => false,
			)
		);
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$items[ $term->taxonomy . ':' . $term->term_id ] = $this->item(
				array( $term->name, $term->slug, $term->description, $term->parent ),
				$term->taxonomy,
				wp_specialchars_decode( $term->name, ENT_QUOTES )
			);
		}
	}

	/**
	 * Lists active plugins with their versions, since plugins can change what pages contain.
	 *
	 * @return array<string, string> Plugin file => version.
	 */
	private function plugin_versions(): array {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$versions = array();
		$site     = new SitePlugins();
		foreach ( get_plugins() as $file => $plugin ) {
			if ( is_plugin_active( $file ) ) {
				// A GitHub plugin can be updated to another commit without a new version number.
				$commit            = $site->package_hash( dirname( $file ) );
				$versions[ $file ] = $plugin['Version'] . ( '' === $commit ? '' : ' ' . $commit );
			}
		}

		return $versions;
	}

	/**
	 * Describes one item.
	 *
	 * @param mixed  $value Value whose change matters.
	 * @param string $kind  Post type, taxonomy, or `styles`, `theme`, `settings`, `plugins`.
	 * @param string $title Name to show, when the item has one.
	 * @param int    $time  When it last changed, or 0 when unknown.
	 * @return array{hash: string, kind: string, title: string, time: int} Item.
	 */
	private function item( mixed $value, string $kind, string $title, int $time = 0 ): array {
		return array(
			'hash'  => hash( 'xxh128', (string) wp_json_encode( $value ) ),
			'kind'  => $kind,
			'title' => $title,
			'time'  => $time,
		);
	}
}
