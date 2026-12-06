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
	 * Reports synced patterns, navigation references, and nested query terms.
	 */
	public function test_reports_unsupported_references(): void {
		$content = '<!-- wp:block {"ref":12} /--><!-- wp:navigation {"ref":4} /-->'
			. '<!-- wp:query {"query":{"perPage":3,"taxQuery":{"category":[5]}}} --><!-- /wp:query -->';

		$problems = UnsupportedBlocks::find( $content );

		$this->assertCount( 3, $problems );
		$this->assertStringContainsString( 'core/block', $problems[0] );
		$this->assertStringContainsString( 'ref', $problems[0] );
		$this->assertStringContainsString( 'query.taxQuery', $problems[2] );
	}

	/**
	 * Accepts blocks without references, including empty values and unrelated attributes.
	 */
	public function test_accepts_supported_content(): void {
		$content = '<!-- wp:query {"query":{"perPage":3,"taxQuery":[]}} --><!-- /wp:query --><!-- wp:paragraph {"ref":1} --><p>x</p><!-- /wp:paragraph -->';

		$this->assertSame( array(), UnsupportedBlocks::find( $content ) );
	}
}
