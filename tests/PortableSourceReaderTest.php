<?php
/**
 * Tests portable source directory traversal and content collection loading.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\PortableSource\PortableSourceReader;

/**
 * Verifies source content is loaded deterministically from the documented tree.
 */
final class PortableSourceReaderTest extends TestCase {
	/**
	 * Reads the fixture page with its stable metadata and untouched block markup.
	 */
	public function test_reads_the_documented_source_content_tree(): void {
		$source = ( new PortableSourceReader() )->read( dirname( __DIR__ ) . '/fixtures/source' );

		$this->assertSame( 'themes/reference-theme', $source['configuration']['theme']['path'] );
		$this->assertSame( array(), $source['posts'] );
		$this->assertCount( 1, $source['pages'] );
		$this->assertSame( '11111111-1111-4111-8111-111111111111', $source['pages'][0]['metadata']['id'] );
		$this->assertSame( 'Portable Fixture Page', $source['pages'][0]['metadata']['title'] );
		$this->assertStringContainsString( '<!-- wp:paragraph -->', $source['pages'][0]['content'] );
	}
}
