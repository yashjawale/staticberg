<?php
/**
 * The post type of the pages generated from Markdown.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

use Staticberg\Traits\Singleton;

/**
 * Keeps documentation apart from the site's own pages, at the addresses of its folders.
 *
 * WordPress gives a post type a single address base and only lets a page be the front page, so this adds
 * the address of each section and front page support.
 */
final class DocsPostType {
	use Singleton;

	/**
	 * Post type name, which themes use in the template name `single-staticberg_doc`.
	 *
	 * @var string
	 */
	public const NAME = 'staticberg_doc';

	/**
	 * Registers the hooks.
	 */
	public function init(): void {
		add_action( 'init', array( $this, 'register' ) );
		add_filter( 'post_type_link', array( $this, 'permalink' ), 10, 2 );
		add_action( 'pre_get_posts', array( $this, 'query_front_page' ) );
		add_filter( 'single_template_hierarchy', array( $this, 'add_page_template' ) );
		add_filter( 'page_template_hierarchy', array( $this, 'add_docs_template' ) );
	}

	/**
	 * Registers the post type and the addresses of the imported sections.
	 */
	public function register(): void {
		$sections = GeneratedPages::get_instance()->sections();
		register_post_type(
			self::NAME,
			array(
				'labels'          => array(
					'name'          => _x( 'Documentation', 'post type general name', 'staticberg' ),
					'singular_name' => _x( 'Documentation page', 'post type singular name', 'staticberg' ),
				),
				'public'          => true,
				'hierarchical'    => true,
				// A site without documentation gets no empty admin menu.
				'show_ui'         => array() !== $sections,
				'show_in_rest'    => true,
				'menu_icon'       => 'dashicons-media-document',
				'menu_position'   => 21,
				'supports'        => array( 'title', 'editor', 'page-attributes' ),
				// The default would put every section under one base.
				'rewrite'         => false,
				'capability_type' => 'page',
				'map_meta_cap'    => true,
				// Import creates these pages; one added by hand would be neither exported nor rebuilt.
				'capabilities'    => array( 'create_posts' => 'do_not_allow' ),
			)
		);
		foreach ( $sections as $section ) {
			add_rewrite_rule( '^(' . preg_quote( $section['directory'], '#' ) . '(?:/.+?)?)/?$', 'index.php?' . self::NAME . '=$matches[1]', 'top' );
		}
	}

	/**
	 * Gives a documentation page the address its file implies, like a page's.
	 *
	 * @param string   $link Address WordPress built.
	 * @param \WP_Post $post Post.
	 * @return string Address.
	 */
	public function permalink( string $link, \WP_Post $post ): string {
		if ( self::NAME !== $post->post_type ) {
			return $link;
		}
		if ( $this->is_front_page_id( $post->ID ) ) {
			return home_url( '/' );
		}

		// Without pretty permalinks there are no section addresses, so WordPress's query form stays.
		return '' === (string) get_option( 'permalink_structure' ) ? $link : home_url( user_trailingslashit( get_page_uri( $post ), 'page' ) );
	}

	/**
	 * Lets the front page query find a documentation page; WordPress looks only for a page there.
	 *
	 * @param \WP_Query $query Query about to run.
	 */
	public function query_front_page( \WP_Query $query ): void {
		$post_id = (int) $query->get( 'page_id' );
		if ( $post_id > 0 && $this->is_front_page_id( $post_id ) && self::NAME === get_post_type( $post_id ) ) {
			$query->set( 'post_type', self::NAME );
		}
	}

	/**
	 * Shows documentation with the theme's page template rather than the one for posts, which often has
	 * an author, a date, and links to other posts. A `single-staticberg_doc` template still comes first.
	 *
	 * @param string[] $templates Template names in order of preference.
	 * @return string[] Template names.
	 */
	public function add_page_template( array $templates ): array {
		if ( $this->shows_docs() ) {
			$position = array_search( 'single.php', $templates, true );
			array_splice( $templates, false === $position ? count( $templates ) : $position, 0, 'page.php' );
		}

		return $templates;
	}

	/**
	 * Keeps the documentation template on the documentation page chosen as the front page, which WordPress
	 * treats as a page.
	 *
	 * @param string[] $templates Template names in order of preference.
	 * @return string[] Template names.
	 */
	public function add_docs_template( array $templates ): array {
		if ( $this->shows_docs() ) {
			array_unshift( $templates, 'single-' . self::NAME . '.php' );
		}

		return $templates;
	}

	/**
	 * Tells whether the current request shows a documentation page.
	 *
	 * @return bool
	 */
	private function shows_docs(): bool {
		$queried = get_queried_object();

		return $queried instanceof \WP_Post && self::NAME === $queried->post_type;
	}

	/**
	 * Tells whether a post is the chosen front page.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private function is_front_page_id( int $post_id ): bool {
		return 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $post_id;
	}
}
