<?php
/**
 * Tests removing feed entries for routes that are absent from static output.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\Build\FeedDocumentProcessor;

/**
 * Verifies RSS and RDF references stay aligned with the exported route set.
 */
final class FeedDocumentProcessorTest extends TestCase {
	/**
	 * Removes private RDF entries and their namespace-qualified sequence references.
	 */
	public function test_removes_unexported_rdf_entries_and_sequence_references(): void {
		$xml = '<?xml version="1.0"?><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><channel><items><rdf:Seq><rdf:li rdf:resource="https://author.test/public/"/><rdf:li rdf:resource="https://author.test/private/"/></rdf:Seq></items></channel><item rdf:about="https://author.test/public/"><link>https://author.test/public/</link></item><item rdf:about="https://author.test/private/"><link>https://author.test/private/</link></item></rdf:RDF>';

		$result = ( new FeedDocumentProcessor() )->process( $xml, 'https://author.test/', array( 'public/index.html' ) );

		$this->assertSame( 1, $result['removed'] );
		$this->assertStringContainsString( 'https://author.test/public/', $result['xml'] );
		$this->assertStringNotContainsString( 'private/', $result['xml'] );
		$document = new \DOMDocument();
		$this->assertTrue( $document->loadXML( $result['xml'], LIBXML_NONET ) );
	}
}
