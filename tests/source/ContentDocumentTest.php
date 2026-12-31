<?php
/**
 * Tests the post and page source file format.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Staticberg\Source\ContentDocument;
use Staticberg\Source\SourceException;

/**
 * Verifies frontmatter parsing, validation, and lossless round-trips.
 */
final class ContentDocumentTest extends TestCase {
	/**
	 * Keeps quotes, backslashes, YAML-looking text, and markup exactly as written.
	 */
	public function test_round_trips_tricky_text_unchanged(): void {
		$body     = "\n<!-- wp:paragraph {\"x\":\"a\\\\b \\u0022q\\u0022\"} -->\n<p>He said \"hi\" \\ ---</p>\n<!-- /wp:paragraph -->\n\n";
		$document = new ContentDocument( 'post', 'hello', 'Tom & "Jerry": a\\b #1', '2026-10-18T10:00:00Z', "two\nlines\n", array( 'news', 'a-b' ), array( 'x' ), 'wide', 'public/media/a.png', 3, $body );

		$parsed = ContentDocument::parse( 'post', 'hello', $document->serialize() );

		$this->assertEquals( $document, $parsed );
	}

	/**
	 * Omits empty optional fields and keeps the file stable between exports.
	 */
	public function test_serializes_only_non_default_fields(): void {
		$document = new ContentDocument( 'page', 'about', 'About', '2026-10-18T10:00:00Z', '', array(), array(), '', '', 0, '<p>Hi</p>' );

		$this->assertSame( "---\ntitle: About\ndate: '2026-10-18T10:00:00Z'\n---\n\n<p>Hi</p>\n", $document->serialize() );
		$this->assertSame( 'content/pages/about.html', $document->file_path() );
	}

	/**
	 * Carries a post's sticky state and format, and writes neither for the defaults.
	 */
	public function test_round_trips_sticky_and_format(): void {
		$document = new ContentDocument( 'post', 'a', 'T', '2026-10-18T10:00:00Z', '', array(), array(), '', '', 0, 'x', true, 'aside' );

		$this->assertSame( "---\ntitle: T\ndate: '2026-10-18T10:00:00Z'\nsticky: true\nformat: aside\n---\n\nx\n", $document->serialize() );
		$this->assertEquals( $document, ContentDocument::parse( 'post', 'a', $document->serialize() ) );

		$plain = ContentDocument::parse( 'post', 'a', "---\ntitle: T\ndate: '2026-10-18T10:00:00Z'\nsticky: false\nformat: standard\n---\n\nx\n" );
		$this->assertFalse( $plain->sticky );
		$this->assertSame( '', $plain->format );
		$this->assertStringNotContainsString( 'sticky', $plain->serialize() );
		$this->assertStringNotContainsString( 'format', $plain->serialize() );
	}

	/**
	 * Stores a custom post type item in its type's folder, with its parent and custom taxonomy terms.
	 */
	public function test_round_trips_a_custom_post_type_item(): void {
		$item = new ContentDocument( 'book', 'series/one', 'One', '2026-10-18T10:00:00Z', '', array( 'news' ), array(), '', '', 0, '<p>x</p>', false, 'aside', array( 'genre' => array( 'sci-fi', 'space' ) ) );
		$file = $item->serialize();

		$this->assertSame( 'content/types/book/series/one.html', $item->file_path() );
		$this->assertSame( 'series', $item->parent_path() );
		$this->assertStringContainsString( "terms: { genre: [sci-fi, space] }\n", $file );
		$this->assertEquals( $item, ContentDocument::parse( 'book', 'series/one', $file ) );
	}

	/**
	 * Keeps an empty title, so an untitled item's export can be imported.
	 */
	public function test_round_trips_an_untitled_item(): void {
		$item = new ContentDocument( 'quote', '12', '', '2026-10-18T10:00:00Z', '', array(), array(), '', '', 0, '<p>x</p>' );
		$file = $item->serialize();

		$this->assertStringContainsString( "title: ''\n", $file );
		$this->assertEquals( $item, ContentDocument::parse( 'quote', '12', $file ) );
	}

	/**
	 * Reads nested page paths as slug and parent.
	 */
	public function test_derives_slug_and_parent_from_path(): void {
		$page = new ContentDocument( 'page', 'docs/install', 'Install', '2026-10-18T10:00:00Z', '', array(), array(), '', '', 0, '' );

		$this->assertSame( 'install', $page->slug() );
		$this->assertSame( 'docs', $page->parent_path() );
	}

	/**
	 * Normalizes timestamps with an offset to UTC.
	 */
	public function test_normalizes_dates_to_utc(): void {
		$parsed = ContentDocument::parse( 'post', 'a', "---\ntitle: T\ndate: '2026-10-18T12:00:00+02:00'\n---\n\nbody\n" );

		$this->assertSame( '2026-10-18T10:00:00Z', $parsed->date );
	}

	/**
	 * Rejects invalid files with a message that names the file.
	 *
	 * @param string $file Complete file contents.
	 * @param string $type Document type.
	 */
	#[DataProvider( 'invalid_files' )]
	public function test_rejects_invalid_files_naming_the_file( string $file, string $type = 'post' ): void {
		try {
			ContentDocument::parse( $type, 'broken', $file );
			$this->fail( 'Expected an invalid_file exception.' );
		} catch ( SourceException $exception ) {
			$this->assertSame( 'invalid_file', $exception->get_error_code() );
			$this->assertStringStartsWith( ContentDocument::file_path_for( $type, 'broken' ), $exception->getMessage() );
		}
	}

	/**
	 * Provides malformed content files.
	 *
	 * @return array<string, array{0: string, 1?: string}>
	 */
	public static function invalid_files(): array {
		return array(
			'no frontmatter'         => array( "<p>Hi</p>\n" ),
			'invalid yaml'           => array( "---\ntitle: [unclosed\n---\n\nx\n" ),
			'not a mapping'          => array( "---\n- a\n---\n\nx\n" ),
			'missing title'          => array( "---\ndate: '2026-10-18T10:00:00Z'\n---\n\nx\n" ),
			'unquoted date'          => array( "---\ntitle: T\ndate: 2026-10-18T10:00:00Z\n---\n\nx\n" ),
			'date without zone'      => array( "---\ntitle: T\ndate: '2026-10-18T10:00:00'\n---\n\nx\n" ),
			'impossible date'        => array( "---\ntitle: T\ndate: '2026-02-30T10:00:00Z'\n---\n\nx\n" ),
			'numeric title'          => array( "---\ntitle: 123\ndate: '2026-10-18T10:00:00Z'\n---\n\nx\n" ),
			'unknown key'            => array( "---\ntitle: T\ndate: '2026-10-18T10:00:00Z'\nstatus: draft\n---\n\nx\n" ),
			'categories not a list'  => array( "---\ntitle: T\ndate: '2026-10-18T10:00:00Z'\ncategories: news\n---\n\nx\n" ),
			'menu order not integer' => array( "---\ntitle: T\ndate: '2026-10-18T10:00:00Z'\nmenuOrder: first\n---\n\nx\n" ),
			'sticky not a boolean'   => array( "---\ntitle: T\ndate: '2026-10-18T10:00:00Z'\nsticky: 'yes'\n---\n\nx\n" ),
			'unknown post format'    => array( "---\ntitle: T\ndate: '2026-10-18T10:00:00Z'\nformat: recipe\n---\n\nx\n" ),
			'sticky page'            => array( "---\ntitle: T\ndate: '2026-10-18T10:00:00Z'\nsticky: true\n---\n\nx\n", 'page' ),
			'sticky custom item'     => array( "---\ntitle: T\ndate: '2026-10-18T10:00:00Z'\nsticky: true\n---\n\nx\n", 'book' ),
			'terms not a mapping'    => array( "---\ntitle: T\ndate: '2026-10-18T10:00:00Z'\nterms: [a]\n---\n\nx\n", 'book' ),
			'terms not lists'        => array( "---\ntitle: T\ndate: '2026-10-18T10:00:00Z'\nterms: { genre: sci-fi }\n---\n\nx\n", 'book' ),
			'built-in under terms'   => array( "---\ntitle: T\ndate: '2026-10-18T10:00:00Z'\nterms: { category: [news] }\n---\n\nx\n", 'book' ),
			'tags on a page'         => array( "---\ntitle: T\ndate: '2026-10-18T10:00:00Z'\ntags: [x]\n---\n\nx\n", 'page' ),
		);
	}
}
