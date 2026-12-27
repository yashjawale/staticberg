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
 * naming a term. The query loop that would list results becomes an empty container the script fills.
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

		return $this->container();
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
	 * @return string Markup.
	 */
	public function container(): string {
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
			'<div class="staticberg-search" data-staticberg-search data-text="%1$s"><p class="staticberg-search__status" role="status"></p><ol class="staticberg-search__results"></ol><button type="button" class="staticberg-search__more wp-element-button" hidden>%2$s</button><noscript><p>%3$s</p></noscript></div>',
			esc_attr( (string) wp_json_encode( $text ) ),
			esc_html__( 'More results', 'staticberg' ),
			esc_html__( 'Search needs JavaScript. Turn it on to see results.', 'staticberg' )
		);
	}
}
