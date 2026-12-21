<?php
/**
 * Marks and protects the pages and menu generated from Markdown.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

use Staticberg\Traits\Singleton;

/**
 * The repository owns these records, so edits in WordPress would be lost on the next import. The editor
 * therefore does not allow them, and export skips them.
 */
final class GeneratedPages {
	use Singleton;

	/**
	 * Post meta holding the source path a generated page or menu comes from.
	 *
	 * @var string
	 */
	public const META = '_staticberg_markdown';

	/**
	 * Option holding the imported sections, which the next export writes back to `site.json`.
	 *
	 * @var string
	 */
	public const OPTION = 'staticberg_docs';

	/**
	 * Registers the hooks that keep generated records read-only and labelled, and style the pages' Markdown.
	 */
	public function init(): void {
		add_filter( 'map_meta_cap', array( $this, 'deny_changes' ), 10, 4 );
		add_filter( 'display_post_states', array( $this, 'add_state' ), 10, 2 );
		add_action( 'wp_enqueue_scripts', array( $this, 'add_markdown_styles' ) );
	}

	/**
	 * Adds styles to block stylesheets, which WordPress prints only where the block is shown.
	 */
	public function add_markdown_styles(): void {
		wp_add_inline_style( 'wp-block-quote', MarkdownAlerts::css() );
		// As on GitHub, a task's checkbox takes the place of the bullet. It is inside a paragraph in a loose list.
		wp_add_inline_style( 'wp-block-list', '.task-list-item{list-style-type:none}.task-list-item>input,.task-list-item>p:first-child>input{margin-block:0 .25em;margin-inline:-1.4em .2em;vertical-align:middle}' );
	}

	/**
	 * Refuses editing and deleting a generated page or menu.
	 *
	 * @param string[] $caps    Primitive capabilities the check requires.
	 * @param string   $cap     Capability being checked.
	 * @param int      $user_id User being checked (unused).
	 * @param mixed[]  $args    Extra arguments; the first is the post ID for post capabilities.
	 * @return string[] Required capabilities.
	 */
	public function deny_changes( array $caps, string $cap, int $user_id, array $args ): array {
		if ( in_array( $cap, array( 'edit_post', 'edit_page', 'delete_post', 'delete_page' ), true ) && isset( $args[0] ) ) {
			// Callers may pass the post object rather than its ID.
			$post = get_post( $args[0] );
			if ( $post instanceof \WP_Post && '' !== $this->source_file( $post->ID ) ) {
				return array( 'do_not_allow' );
			}
		}

		return $caps;
	}

	/**
	 * Labels generated pages in the admin list.
	 *
	 * @param array<string, string> $states Labels of the post.
	 * @param \WP_Post              $post   Listed post.
	 * @return array<string, string> Labels.
	 */
	public function add_state( array $states, \WP_Post $post ): array {
		$file = $this->source_file( $post->ID );
		if ( '' !== $file ) {
			// WordPress prints post states without escaping them.
			/* translators: %s: Markdown file path. */
			$states['staticberg_markdown'] = esc_html( sprintf( __( 'Generated from %s', 'staticberg' ), $file ) );
		}

		return $states;
	}

	/**
	 * Gets the Markdown file a post was generated from.
	 *
	 * @param int $post_id Post ID.
	 * @return string Source path, or an empty string for a post that was not generated.
	 */
	public function source_file( int $post_id ): string {
		return (string) get_post_meta( $post_id, self::META, true );
	}

	/**
	 * Gets the sections of the last import.
	 *
	 * @return list<array{title: string, directory: string}> Sections; empty when it had none.
	 */
	public function sections(): array {
		return array_values( (array) get_option( self::OPTION, array() ) );
	}

	/**
	 * Records the sections of an import, forgetting any earlier ones.
	 *
	 * @param list<array{title: string, directory: string}> $sections Imported sections.
	 */
	public function save_sections( array $sections ): void {
		if ( array() === $sections ) {
			delete_option( self::OPTION );
			return;
		}
		update_option( self::OPTION, $sections, false );
	}
}
