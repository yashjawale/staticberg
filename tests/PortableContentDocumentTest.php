<?php
/**
 * Tests portable Gutenberg content document parsing and serialization.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Staticberg\PortableSource\PortableContentDocument;

/**
 * Verifies version-1 frontmatter validation and verbatim content preservation.
 */
final class PortableContentDocumentTest extends TestCase {
	/**
	 * Parses the documented source fixture and preserves its Gutenberg body.
	 */
	public function test_parses_fixture_content_without_changing_the_block_markup(): void {
		$path     = dirname( __DIR__ ) . '/fixtures/source/content/pages/portable-fixture.html';
		$document = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a local checked-in content fixture; no remote URL is requested.
		$parsed   = ( new PortableContentDocument() )->parse( $document, 'portable-fixture' );

		$this->assertSame( 'Portable Fixture Page', $parsed['metadata']['title'] );
		$this->assertSame( 'portable-fixture', $parsed['metadata']['slug'] );
		$this->assertSame( 'published', $parsed['metadata']['status'] );
		$this->assertSame( "<!-- wp:paragraph -->\n<p>Portable Gutenberg content fixture.</p>\n<!-- /wp:paragraph -->\n", $parsed['content'] );
	}

	/**
	 * Serializes parsed metadata and content back to a semantically equivalent document.
	 */
	public function test_serialization_round_trips_frontmatter_and_content(): void {
		$path       = dirname( __DIR__ ) . '/fixtures/source/content/pages/portable-fixture.html';
		$document   = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a local checked-in content fixture; no remote URL is requested.
		$processor  = new PortableContentDocument();
		$parsed     = $processor->parse( $document, 'portable-fixture' );
		$serialized = $processor->serialize( $parsed['metadata'], $parsed['content'] );
		$this->assertStringNotContainsString( "slug: portable-fixture\n", $serialized );
		$this->assertStringNotContainsString( "status: published\n", $serialized );
		$round_trip = $processor->parse( $serialized, 'portable-fixture' );

		$this->assertSame( $parsed, $round_trip );
	}

	/**
	 * Rejects malformed or unsupported portable documents.
	 *
	 * @param string $document Invalid portable content document.
	 */
	#[DataProvider( 'invalid_documents' )]
	public function test_rejects_invalid_documents( string $document ): void {
		$this->expectException( \InvalidArgumentException::class );
		( new PortableContentDocument() )->parse( $document, 'example' );
	}

	/**
	 * Supplies invalid portable document examples.
	 *
	 * @return array<string, array{string}> Invalid document samples.
	 */
	public static function invalid_documents(): array {
		$valid_frontmatter = "---\nid: 11111111-1111-4111-8111-111111111111\ntitle: Example\ndate: \"2026-10-26T00:00:00Z\"\n";

		return array(
			'missing frontmatter'  => array( '<!-- wp:paragraph --><p>Body</p><!-- /wp:paragraph -->' ),
			'redundant status'     => array( $valid_frontmatter . "status: published\n---\n" ),
			'unknown field'        => array( $valid_frontmatter . "unknown: value\n---\n" ),
			'redundant slug field' => array( str_replace( 'title: Example', "title: Example\nslug: example", $valid_frontmatter ) . "---\n" ),
			'invalid date'         => array( str_replace( '2026-10-26T00:00:00Z', '2026-02-30T00:00:00Z', $valid_frontmatter ) . "---\n" ),
		);
	}
}
