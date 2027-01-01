<?php
/**
 * Tests filtering feeds and sitemaps to exported content routes.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\Build\RenderException;
use Staticberg\Build\XmlRouteFilter;

/**
 * Verifies feeds, sitemaps, and sitemap indexes stay aligned with the exported route set.
 */
final class XmlRouteFilterTest extends TestCase {
	/**
	 * Removes private RDF entries and their namespace-qualified sequence references.
	 */
	public function test_removes_unexported_rdf_entries_and_sequence_references(): void {
		$xml = '<?xml version="1.0"?><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><channel><items><rdf:Seq><rdf:li rdf:resource="https://author.test/public/"/><rdf:li rdf:resource="https://author.test/private/"/></rdf:Seq></items></channel><item rdf:about="https://author.test/public/"><link>https://author.test/public/</link></item><item rdf:about="https://author.test/private/"><link>https://author.test/private/</link></item></rdf:RDF>';

		$result = ( new XmlRouteFilter() )->filter_feed( $xml, 'https://author.test/', array( 'public/index.html' ) );

		$this->assertSame( 1, $result['removed'] );
		$this->assertStringContainsString( 'https://author.test/public/', $result['xml'] );
		$this->assertStringNotContainsString( 'private/', $result['xml'] );
		$document = new \DOMDocument();
		$this->assertTrue( $document->loadXML( $result['xml'], LIBXML_NONET ) );
	}

	/**
	 * Removes locations absent from the planned output without damaging the XML document.
	 */
	public function test_removes_private_and_unsupported_locations(): void {
		$xml = '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://author.test/public/</loc></url><url><loc>https://author.test/private/</loc></url><url><loc>https://external.test/elsewhere/</loc></url></urlset>';

		$result = ( new XmlRouteFilter() )->filter_sitemap( $xml, 'https://author.test/', array( 'public/index.html' ) );

		$this->assertSame( 2, $result['removed'] );
		$this->assertStringContainsString( 'https://author.test/public/', $result['xml'] );
		$this->assertStringNotContainsString( 'private/', $result['xml'] );
		$this->assertStringNotContainsString( 'external.test', $result['xml'] );
		$document = new \DOMDocument();
		$this->assertTrue( $document->loadXML( $result['xml'], LIBXML_NONET ) );
	}

	/**
	 * Retains post type and exported taxonomy sitemaps and excludes other taxonomy and author sitemaps.
	 */
	public function test_filters_unsupported_sitemap_providers(): void {
		$xml = '<sitemapindex><sitemap><loc>https://author.test/wp-sitemap-posts-post-1.xml</loc></sitemap><sitemap><loc>https://author.test/wp-sitemap-posts-page-1.xml</loc></sitemap><sitemap><loc>https://author.test/wp-sitemap-posts-staticberg_doc-1.xml</loc></sitemap><sitemap><loc>https://author.test/wp-sitemap-posts-book-review-2.xml</loc></sitemap><sitemap><loc>https://author.test/wp-sitemap-taxonomies-category-1.xml</loc></sitemap><sitemap><loc>https://author.test/wp-sitemap-taxonomies-book-genre-2.xml</loc></sitemap><sitemap><loc>https://author.test/wp-sitemap-taxonomies-post_format-1.xml</loc></sitemap><sitemap><loc>https://author.test/wp-sitemap-taxonomies-genre-1.xml</loc></sitemap><sitemap><loc>https://author.test/wp-sitemap-users-1.xml</loc></sitemap></sitemapindex>';

		$result = ( new XmlRouteFilter() )->filter_sitemap_index( $xml, array( 'category', 'post_tag', 'book-genre' ) );

		$this->assertSame(
			array(
				'https://author.test/wp-sitemap-posts-post-1.xml',
				'https://author.test/wp-sitemap-posts-page-1.xml',
				'https://author.test/wp-sitemap-posts-staticberg_doc-1.xml',
				'https://author.test/wp-sitemap-posts-book-review-2.xml',
				'https://author.test/wp-sitemap-taxonomies-category-1.xml',
				'https://author.test/wp-sitemap-taxonomies-book-genre-2.xml',
			),
			$result['urls']
		);
		$this->assertStringNotContainsString( 'wp-sitemap-users', $result['xml'] );
		$this->assertStringNotContainsString( 'post_format', $result['xml'] );
		$this->assertStringNotContainsString( 'taxonomies-genre-', $result['xml'] );
	}

	/**
	 * Keeps Atom entries whose link attribute is exported and drops those without a usable link.
	 */
	public function test_filters_atom_entries_by_link_attribute(): void {
		$xml = '<feed xmlns="http://www.w3.org/2005/Atom"><entry><link href="https://author.test/public/"/></entry><entry><link href="https://author.test/private/"/></entry><entry><title>No link</title></entry></feed>';

		$result = ( new XmlRouteFilter() )->filter_feed( $xml, 'https://author.test/', array( 'public/index.html' ) );

		$this->assertSame( 2, $result['removed'] );
		$this->assertStringContainsString( 'https://author.test/public/', $result['xml'] );
		$this->assertStringNotContainsString( 'private/', $result['xml'] );
	}

	/**
	 * Removes sitemap entries without a location, as well as ones with a blank location.
	 */
	public function test_removes_sitemap_entries_without_a_usable_location(): void {
		$xml = '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://author.test/public/</loc></url><url><lastmod>2026-01-01</lastmod></url><url><loc> </loc></url></urlset>';

		$result = ( new XmlRouteFilter() )->filter_sitemap( $xml, 'https://author.test/', array( 'public/index.html' ) );

		$this->assertSame( 2, $result['removed'] );
	}

	/**
	 * Reports malformed XML as a typed error instead of returning an empty document.
	 */
	public function test_rejects_malformed_xml(): void {
		$filter = new XmlRouteFilter();

		foreach ( array( 'filter_feed', 'filter_sitemap' ) as $method ) {
			try {
				$filter->$method( '<broken', 'https://author.test/', array() );
				$this->fail( $method . ' accepted malformed XML.' );
			} catch ( RenderException $exception ) {
				$this->assertSame( 'invalid_xml', $exception->get_error_code() );
			}
		}
		$this->expectException( RenderException::class );
		$filter->filter_sitemap_index( '<broken', array() );
	}
}
