<?php
/**
 * Tests filtering WordPress sitemap locations against the static route plan.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\Build\SitemapDocumentProcessor;

/**
 * Verifies private and unsupported sitemap URLs are removed while exported URLs remain.
 */
final class SitemapDocumentProcessorTest extends TestCase {
	/**
	 * Removes locations absent from the planned output without damaging the XML document.
	 */
	public function test_removes_private_and_unsupported_locations(): void {
		$xml = '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://author.test/public/</loc></url><url><loc>https://author.test/private/</loc></url><url><loc>https://external.test/elsewhere/</loc></url></urlset>';

		$result = ( new SitemapDocumentProcessor() )->process( $xml, 'https://author.test/', array( 'public/index.html' ) );

		$this->assertSame( 2, $result['removed'] );
		$this->assertStringContainsString( 'https://author.test/public/', $result['xml'] );
		$this->assertStringNotContainsString( 'private/', $result['xml'] );
		$this->assertStringNotContainsString( 'external.test', $result['xml'] );
		$document = new \DOMDocument();
		$this->assertTrue( $document->loadXML( $result['xml'], LIBXML_NONET ) );
	}
}
