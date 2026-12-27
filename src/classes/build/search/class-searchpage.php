<?php
/**
 * Renders the theme's search template as the static results page.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Traits\Singleton;

/**
 * Changes how WordPress answers a build's request for the search template.
 *
 * The build asks for an empty search, so the page shows the theme's own header, search box, and layout without
 * naming a term. The query loop that would list results becomes an empty container the script fills; the loop's No
 * Results block is kept in it, for the script to show when a search finds nothing.
 */
final class SearchPage {
	use Singleton;

	/**
	 * Whether the container has been placed on this request.
	 *
	 * @var bool
	 */
	private bool $placed = false;

	/**
	 * Adds the filters. Only a build's own render requests may call this.
	 */
	public function register_hooks(): void {
		add_filter( 'pre_render_block', array( $this, 'replace_results' ), 10, 2 );
		add_filter( 'render_block_data', array( $this, 'hide_search_term' ) );
		add_filter( 'document_title_parts', array( $this, 'name_page' ) );
	}

	/**
	 * Puts the results container where the template would list the results.
	 *
	 * @param string|null          $pre   Output that replaces the block, or null to render it.
	 * @param array<string, mixed> $block Parsed block.
	 * @return string|null The container for the first loop over the main query, nothing for later ones.
	 */
	public function replace_results( ?string $pre, array $block ): ?string {
		// Loops with their own query, such as "More posts", are part of the theme's design and stay.
		if ( 'core/query' !== ( $block['blockName'] ?? '' ) || empty( $block['attrs']['query']['inherit'] ) || ! is_search() ) {
			return $pre;
		}
		if ( $this->placed ) {
			return '';
		}
		$this->placed = true;

		return $this->container( $this->render_no_results( $block ) );
	}

	/**
	 * Makes the title block say "Search results" rather than quote the empty term.
	 *
	 * @param array<string, mixed> $block Parsed block.
	 * @return array<string, mixed> Block to render.
	 */
	public function hide_search_term( array $block ): array {
		if ( 'core/query-title' === ( $block['blockName'] ?? '' ) && 'search' === ( $block['attrs']['type'] ?? '' ) && is_search() ) {
			$block['attrs']['showSearchTerm'] = false;
		}

		return $block;
	}

	/**
	 * Titles the document "Search".
	 *
	 * @param array<string, string> $parts Parts of the document title.
	 * @return array<string, string> Parts to use.
	 */
	public function name_page( array $parts ): array {
		if ( is_search() ) {
			$parts['title'] = __( 'Search', 'staticberg' );
			unset( $parts['page'] );
		}

		return $parts;
	}

	/**
	 * Writes the empty results area with the text the script shows, translated for the site's language.
	 *
	 * The published site has no WordPress, so the script cannot translate and receives finished strings.
	 *
	 * @param string $no_results The theme's No Results block, rendered; empty to use the built-in message.
	 * @return string Markup.
	 */
	public function container( string $no_results = '' ): string {
		$text = array(
			'prompt'  => __( 'Type something to search for.', 'staticberg' ),
			'loading' => __( 'Searching…', 'staticberg' ),
			/* translators: %s: search term. */
			'none'    => __( 'No results for “%s”.', 'staticberg' ),
			/* translators: 1: search term, 2: number of results. */
			'found'   => __( 'Results for “%1$s”: %2$d', 'staticberg' ),
			'failed'  => __( 'Search could not be loaded. Try again later.', 'staticberg' ),
		);

		return sprintf(
			'<div class="staticberg-search" data-staticberg-search data-text="%1$s"><p class="staticberg-search__status" role="status"></p><ol class="staticberg-search__results"></ol><button type="button" class="staticberg-search__more wp-element-button" hidden>%2$s</button>%4$s<noscript><p>%3$s</p></noscript></div>',
			esc_attr( (string) wp_json_encode( $text ) ),
			esc_html__( 'More results', 'staticberg' ),
			esc_html__( 'Search needs JavaScript. Turn it on to see results.', 'staticberg' ),
			// The wrapper carries `hidden`, which a theme's display rule on the block itself cannot undo.
			'' === $no_results ? '' : '<div class="staticberg-search__none" hidden>' . $no_results . '</div>'
		);
	}

	/**
	 * Renders the No Results block of a query loop as core prints it when nothing is found.
	 *
	 * @param array<string, mixed> $query_block Parsed Query Loop block.
	 * @return string Markup, or nothing when the loop has no such block.
	 */
	private function render_no_results( array $query_block ): string {
		$block = $this->find_no_results( $query_block['innerBlocks'] ?? array() );
		if ( null === $block ) {
			return '';
		}

		// Core prints the block only when the main query found nothing, and the build's empty search matches every post.
		global $wp_query;
		$found = $wp_query;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below; core reads the global query, with no other way to ask for this block.
		$wp_query = new \WP_Query();
		try {
			return ( new \WP_Block( $block, array( 'query' => array( 'inherit' => true ) ) ) )->render();
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Puts back the query saved above.
			$wp_query = $found;
		}
	}

	/**
	 * Finds a loop's No Results block, at any depth, leaving out those of loops nested in it.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @return array<string, mixed>|null The block, or null.
	 */
	private function find_no_results( array $blocks ): ?array {
		foreach ( $blocks as $block ) {
			$name = $block['blockName'] ?? '';
			if ( 'core/query-no-results' === $name ) {
				return $block;
			}
			$inner = 'core/query' === $name ? null : $this->find_no_results( $block['innerBlocks'] ?? array() );
			if ( null !== $inner ) {
				return $inner;
			}
		}

		return null;
	}
}
