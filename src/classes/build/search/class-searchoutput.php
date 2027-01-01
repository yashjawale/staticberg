<?php
/**
 * Adds search to the pages and files of a static build.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Source\SourceFilesystem;

/**
 * Prepares pages for {@see SearchIndexer} and writes the index and the files the results page needs.
 */
final class SearchOutput {
	/**
	 * Indexes the finished pages and adds the files the results page needs.
	 *
	 * @param BuildState $state Build whose routes are all written.
	 * @throws RenderException When a file cannot be written or Pagefind fails.
	 */
	public function write_index( BuildState $state ): void {
		$output  = trailingslashit( $state->output_dir );
		$indexer = new SearchIndexer();
		foreach ( SiteSearch::ASSET_FILES as $file ) {
			$path = SiteSearch::ASSET_DIRECTORY . '/' . $file;
			SourceFilesystem::write_file( $output . $path, SourceFilesystem::read_file( dirname( __DIR__, 3 ) . '/search/' . $file ) );
			$state->assets->copied[ $path ] = true;
		}
		// Removed first, so repeating a step that was interrupted does not leave parts of two indexes.
		SourceFilesystem::remove_tree( $output . SiteSearch::INDEX_DIRECTORY );
		$indexer->index( $state->output_dir, $indexer->binary() );
		foreach ( array_keys( SourceFilesystem::list_files( $output . SiteSearch::INDEX_DIRECTORY ) ) as $file ) {
			$state->assets->copied[ SiteSearch::INDEX_DIRECTORY . '/' . $file ] = true;
		}
		$state->indexed = true;
	}

	/**
	 * Adds search to one rewritten page: the results page gets its files, content gets indexed.
	 *
	 * @param BuildState           $state Current build.
	 * @param array<string, mixed> $route Route the page is written to.
	 * @param string               $html  Rewritten page, updated.
	 * @throws RenderException When the results page cannot be parsed.
	 */
	public function add_to_page( BuildState $state, array $route, string &$html ): void {
		$markup = new SearchMarkup();
		if ( ! empty( $route['search_page'] ) ) {
			// Translated for the visitors of the site, not for whoever happens to run the build.
			$switched  = switch_to_locale( get_locale() );
			$container = SearchPage::get_instance()->container();
			if ( $switched ) {
				restore_previous_locale();
			}
			$markup->complete_results_page( $html, $container, rtrim( $state->destination_url, '/' ) . '/' . SiteSearch::ASSET_DIRECTORY, SiteSearch::asset_version() );
			return;
		}
		if ( ! empty( $route['expected_404'] ) ) {
			$markup->exclude( $html );
			return;
		}
		$source = $state->sources[ $route['path'] ] ?? null;
		// Only single posts, pages, and custom post type items: listings and archives repeat their text. The posts page is a listing too.
		if ( 'post' !== ( $source['type'] ?? '' ) || ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_for_posts' ) === $source['id'] ) ) {
			return;
		}
		$markup->mark_content(
			$html,
			trim( html_entity_decode( wp_strip_all_tags( get_the_title( $source['id'] ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ),
			(string) get_post_type( $source['id'] ),
			'' === trim( (string) get_post_field( 'post_content', $source['id'] ) )
		);
	}
}
