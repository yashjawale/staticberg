<?php
/**
 * Tests detection of block references that source cannot represent.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\Source\UnsupportedBlocks;

/**
 * Verifies database-ID references are reported instead of silently breaking.
 */
final class UnsupportedBlocksTest extends TestCase {
	/**
	 * Reports references source cannot carry: authors, parents of posts, and links that do not say what they point at.
	 */
	public function test_reports_unsupported_references(): void {
		$content = '<!-- wp:latest-posts {"selectedAuthor":2} /-->'
			. '<!-- wp:query {"query":{"author":"2"}} --><!-- /wp:query -->'
			. '<!-- wp:query {"query":{"postType":"post","parents":[4]}} --><!-- /wp:query -->'
			. '<!-- wp:navigation-link {"label":"Shop","id":9,"kind":"post-type","url":"/shop/"} /-->';

		$problems = UnsupportedBlocks::find( $content );

		$this->assertCount( 4, $problems, implode( "\n", $problems ) );
		$this->assertStringContainsString( 'core/latest-posts block uses "selectedAuthor"', $problems[0] );
		$this->assertStringContainsString( '"query.author"', $problems[1] );
		$this->assertStringContainsString( '"query.parents"', $problems[2] );
		$this->assertStringContainsString( 'core/navigation-link', $problems[3] );
	}

	/**
	 * Accepts references that source can express: patterns, menus, pages, and terms.
	 */
	public function test_accepts_portable_references(): void {
		$content = '<!-- wp:block {"ref":12} /--><!-- wp:navigation {"ref":4} /--><!-- wp:page-list {"parentPageID":7} /-->'
			. '<!-- wp:navigation-link {"label":"Docs","id":3,"kind":"post-type","type":"page","url":"/docs/"} /-->'
			. '<!-- wp:latest-posts {"categories":[{"id":3,"value":"News"}]} /-->'
			. '<!-- wp:query {"query":{"postType":"page","exclude":[8],"parents":[4],"taxQuery":{"category":[5],"post_tag":[6]}}} --><!-- /wp:query -->'
			. '<!-- wp:gallery {"ids":[1,2]} --><!-- /wp:gallery -->';

		$this->assertSame( array(), UnsupportedBlocks::find( $content ) );
	}

	/**
	 * Accepts custom post type items and custom taxonomy terms, which source carries.
	 */
	public function test_accepts_custom_types_and_taxonomies(): void {
		$content = '<!-- wp:query {"query":{"postType":"product","exclude":[8],"parents":[4],"taxQuery":{"include":{"genre":[5]}}}} --><!-- /wp:query -->'
			. '<!-- wp:navigation-link {"label":"Shop","id":9,"kind":"post-type","type":"product","url":"/shop/"} /-->';

		$this->assertSame( array(), UnsupportedBlocks::find( $content ) );
	}

	/**
	 * Accepts blocks without references, including empty values and unrelated attributes.
	 */
	public function test_accepts_supported_content(): void {
		$content = '<!-- wp:query {"query":{"perPage":3,"taxQuery":[]}} --><!-- /wp:query --><!-- wp:paragraph {"ref":1} --><p>x</p><!-- /wp:paragraph -->';

		$this->assertSame( array(), UnsupportedBlocks::find( $content ) );
	}
}
