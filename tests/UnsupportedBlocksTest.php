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
	 * Reports references to entities source cannot name: nested query terms and menu links to other post types.
	 */
	public function test_reports_unsupported_references(): void {
		$content = '<!-- wp:latest-posts {"categories":[3]} /-->'
			. '<!-- wp:navigation-link {"label":"Shop","id":9,"kind":"post-type","type":"product","url":"/shop/"} /-->'
			. '<!-- wp:query {"query":{"perPage":3,"taxQuery":{"category":[5]}}} --><!-- /wp:query -->';

		$problems = UnsupportedBlocks::find( $content );

		$this->assertCount( 3, $problems );
		$this->assertStringContainsString( 'core/latest-posts', $problems[0] );
		$this->assertStringContainsString( 'query.taxQuery', $problems[1] );
		$this->assertStringContainsString( 'core/navigation-link', $problems[2] );
	}

	/**
	 * Accepts references that source can express: patterns, menus, pages, and terms.
	 */
	public function test_accepts_portable_references(): void {
		$content = '<!-- wp:block {"ref":12} /--><!-- wp:navigation {"ref":4} /--><!-- wp:page-list {"parentPageID":7} /-->'
			. '<!-- wp:navigation-link {"label":"Docs","id":3,"kind":"post-type","type":"page","url":"/docs/"} /-->';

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
