<?php
/**
 * Tests the changes search makes to rendered pages.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\Build\SearchMarkup;

/**
 * Verifies which forms and links are pointed at the results page, and what gets indexed.
 */
final class SearchMarkupTest extends TestCase {
	/** WordPress home URL, installed in a subdirectory. */
	private const SITE = 'http://localhost:8890/wp/';

	/** Results page on that site. */
	private const RESULTS = 'http://localhost:8890/wp/search/';

	/**
	 * Confirms the Search block submits to the results page, while other search forms are left alone.
	 */
	public function test_only_this_sites_search_block_is_pointed_at_the_results_page(): void {
		$html = '<html><body>'
			. '<form class="wp-block-search__button-outside wp-block-search" action="http://localhost:8890/wp/"><input name="s"></form>'
			. '<form class="wp-block-search" action="https://elsewhere.example/"><input name="s"></form>'
			. '<form class="custom-search" action="http://localhost:8890/wp/"><input name="s"></form>'
			. '</body></html>';

		( new SearchMarkup() )->point_at_results( $html, self::SITE, self::RESULTS );

		$this->assertStringContainsString( 'wp-block-search__button-outside wp-block-search" action="' . self::RESULTS . '"', $html );
		$this->assertStringContainsString( 'action="https://elsewhere.example/"', $html );
		$this->assertStringContainsString( 'class="custom-search" action="http://localhost:8890/wp/"', $html );
	}

	/**
	 * Confirms plain search links move to the results page and narrowed or unrelated ones do not.
	 */
	public function test_plain_search_links_are_pointed_at_the_results_page(): void {
		$html = '<html><body>'
			. '<a href="http://localhost:8890/wp/?s=snow+fall">absolute</a>'
			. '<a href="?s=ice">relative</a>'
			. '<a href="http://localhost:8890/wp/?s=ice&amp;post_type=page">narrowed</a>'
			. '<a href="http://localhost:8890/wp/about/?s=ice">other page</a>'
			. '<a href="https://elsewhere.example/?s=ice">external</a>'
			. '</body></html>';

		( new SearchMarkup() )->point_at_results( $html, self::SITE, self::RESULTS );

		$this->assertStringContainsString( 'href="' . self::RESULTS . '?s=snow%20fall"', $html );
		$this->assertStringContainsString( 'href="' . self::RESULTS . '?s=ice">relative', $html );
		$this->assertStringContainsString( '?s=ice&amp;post_type=page">narrowed', $html );
		$this->assertStringContainsString( '/wp/about/?s=ice">other page', $html );
		$this->assertStringContainsString( 'href="https://elsewhere.example/?s=ice"', $html );
	}

	/**
	 * Confirms a page without search markup is returned exactly as rendered.
	 */
	public function test_a_page_without_search_is_untouched(): void {
		$html = "<!DOCTYPE html>\n<html><body><p>Hello</p></body></html>";
		$same = $html;

		( new SearchMarkup() )->point_at_results( $same, self::SITE, self::RESULTS );

		$this->assertSame( $html, $same );
	}

	/**
	 * Confirms only the author's content is indexed, so the template's text and the title do not open results.
	 */
	public function test_only_the_post_content_is_indexed_when_the_template_has_it(): void {
		$html = '<html><head><meta charset="utf-8"></head><body><main><h1 class="wp-block-post-title">Snow</h1><p>Written by someone</p>'
			. '<div class="entry-content wp-block-post-content"><p>Text</p><nav>Contents</nav></div>'
			. '<div class="wp-block-query"><div class="wp-block-post-content">Another post</div></div></main></body></html>';

		( new SearchMarkup() )->mark_content( $html, 'Snow: a "guide"', 'page' );

		$this->assertSame( 1, substr_count( $html, 'data-pagefind-body' ) );
		$this->assertStringContainsString( 'class="entry-content wp-block-post-content" data-pagefind-body', $html );
		$this->assertStringContainsString( '<nav data-pagefind-ignore="true">', $html );
		$this->assertStringContainsString( 'data-pagefind-meta="title[content]" content="Snow: a &quot;guide&quot;"', $html );
		$this->assertStringContainsString( 'data-pagefind-filter="type[content]" content="page"', $html );
		$this->assertStringNotContainsString( '<span data-pagefind-body', $html );
	}

	/**
	 * Confirms a template without the Post Content block has its main area indexed, less the title and lists.
	 */
	public function test_the_main_area_is_indexed_when_the_template_has_no_post_content(): void {
		$html = '<html><head></head><body><header>Menu</header><main><h1 class="wp-block-post-title">Snow</h1><p>Text</p><div class="wp-block-query">Other posts</div></main></body></html>';

		( new SearchMarkup() )->mark_content( $html, 'Snow', 'post' );

		$this->assertStringContainsString( '<main data-pagefind-body', $html );
		$this->assertStringContainsString( 'class="wp-block-post-title" data-pagefind-ignore="true"', $html );
		$this->assertStringContainsString( 'class="wp-block-query" data-pagefind-ignore="true"', $html );
		$this->assertStringNotContainsString( '<header data-pagefind', $html );
	}

	/**
	 * Confirms a post with no content is indexed by its title, not by the template's text.
	 */
	public function test_a_post_without_content_is_indexed_by_its_title(): void {
		$html = '<html><head></head><body><main><p>Written by someone</p></main></body></html>';

		( new SearchMarkup() )->mark_content( $html, 'Walrus & friends', 'post', true );

		$this->assertSame( 1, substr_count( $html, 'data-pagefind-body' ) );
		$this->assertMatchesRegularExpression( '#<span data-pagefind-body(="")? hidden(="")?>Walrus &amp; friends</span>#', $html );
	}

	/**
	 * Confirms the results page gets its files, a container when the theme gave none, and stays out of the index.
	 */
	public function test_the_results_page_is_completed_when_the_theme_has_no_results_loop(): void {
		$html = '<html><head></head><body><main><h1>Search results</h1></main></body></html>';

		( new SearchMarkup() )->complete_results_page( $html, '<div data-staticberg-search></div>', 'https://example.org/project/staticberg-search', 'abc123' );

		$this->assertMatchesRegularExpression( '#<h1>Search results</h1><div data-staticberg-search(="")?></div></main>#', $html );
		$this->assertStringContainsString( 'href="https://example.org/project/staticberg-search/search.css?ver=abc123"', $html );
		$this->assertStringContainsString( 'type="module" src="https://example.org/project/staticberg-search/search.js?ver=abc123"', $html );
		$this->assertStringContainsString( '<body data-pagefind-ignore="all">', $html );
	}

	/**
	 * Confirms a container the render already placed is not added again.
	 */
	public function test_an_existing_results_container_is_kept_alone(): void {
		$html = '<html><head></head><body><main><div data-staticberg-search></div></main></body></html>';

		( new SearchMarkup() )->complete_results_page( $html, '<div data-staticberg-search></div>', 'https://example.org/staticberg-search', 'abc123' );

		$this->assertSame( 1, substr_count( $html, '<div data-staticberg-search' ) );
	}
}
