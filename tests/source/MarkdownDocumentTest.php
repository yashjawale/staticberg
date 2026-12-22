<?php
/**
 * Markdown frontmatter and section configuration tests.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Staticberg\Source\MarkdownDocument;
use Staticberg\Source\SiteSettingsDocument;
use Staticberg\Source\SourceException;
use Staticberg\Source\ThemeDeclaration;

/**
 * Covers how a Markdown file becomes a page path and which configuration is accepted.
 */
final class MarkdownDocumentTest extends TestCase {
	/**
	 * Frontmatter is read and an index file takes its folder's address.
	 */
	public function test_parses_frontmatter_and_derives_the_page_path(): void {
		$document = MarkdownDocument::parse( 'references/advanced/index.md', "---\r\ntitle: Advanced\r\norder: 3\r\n---\r\nBody\r\n" );

		$this->assertSame( 'references/advanced', $document->path );
		$this->assertSame( 'Advanced', $document->title );
		$this->assertSame( 3, $document->order );
		$this->assertSame( "Body\n", $document->body );
	}

	/**
	 * The menu label defaults to the title, and a page can leave the menu.
	 */
	public function test_reads_navigation_keys(): void {
		$plain = MarkdownDocument::parse( 'references/a.md', "---\ntitle: A long title\n---\n" );
		$menu  = MarkdownDocument::parse( 'references/a.md', "---\ntitle: A long title\nnavLabel: Short\nvisibility: hidden\n---\n" );

		$this->assertSame( 'A long title', $plain->label() );
		$this->assertFalse( $plain->hidden );
		$this->assertSame( 'Short', $menu->label() );
		$this->assertTrue( $menu->hidden );
	}

	/**
	 * Empty frontmatter is allowed here; the reader decides which documents need a title.
	 */
	public function test_accepts_empty_frontmatter(): void {
		$document = MarkdownDocument::parse( 'references/index.md', "---\n---\n" );

		$this->assertSame( '', $document->title );
		$this->assertNull( $document->order );
	}

	/**
	 * Invalid names and frontmatter are reported with a stable code.
	 *
	 * @param string $file     Source path.
	 * @param string $contents File contents.
	 * @param string $code     Expected error code.
	 */
	#[DataProvider( 'invalid_documents' )]
	public function test_rejects_invalid_documents( string $file, string $contents, string $code ): void {
		try {
			MarkdownDocument::parse( $file, $contents );
			$this->fail( 'The document must be rejected.' );
		} catch ( SourceException $exception ) {
			$this->assertSame( $code, $exception->get_error_code() );
			$this->assertSame( $file, $exception->get_source_path() );
		}
	}

	/**
	 * Lists documents that must be refused.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public static function invalid_documents(): array {
		return array(
			'uppercase name' => array( 'references/README.md', "---\ntitle: A\n---\n", 'invalid_path' ),
			'space'          => array( 'references/my page.md', "---\ntitle: A\n---\n", 'invalid_path' ),
			'reserved'       => array( 'references/feed.md', "---\ntitle: A\n---\n", 'invalid_path' ),
			'number'         => array( 'references/2.md', "---\ntitle: A\n---\n", 'invalid_path' ),
			'no frontmatter' => array( 'references/a.md', "# Title\n", 'invalid_file' ),
			'unknown key'    => array( 'references/a.md', "---\ntitle: A\ndraft: true\n---\n", 'invalid_file' ),
			'text order'     => array( 'references/a.md', "---\ntitle: A\norder: first\n---\n", 'invalid_file' ),
			'visibility'     => array( 'references/a.md', "---\ntitle: A\nvisibility: draft\n---\n", 'invalid_file' ),
		);
	}

	/**
	 * Sections are read from and written back to site.json.
	 */
	public function test_sections_round_trip_through_site_settings(): void {
		$sections = array(
			array(
				'title'     => 'References',
				'directory' => 'references',
			),
		);
		$json     = SiteSettingsDocument::serialize(
			array(),
			ThemeDeclaration::from_array(
				array(
					'source' => 'local',
					'slug'   => 'docs',
				),
				''
			),
			$sections
		);

		$this->assertSame( $sections, SiteSettingsDocument::parse_docs( $json ) );
	}

	/**
	 * Unsafe, reserved, repeated, and empty section lists are refused.
	 *
	 * @param string $docs JSON value of `docs`.
	 */
	#[DataProvider( 'invalid_sections' )]
	public function test_rejects_invalid_sections( string $docs ): void {
		$this->expectException( SourceException::class );

		SiteSettingsDocument::parse_docs( '{"formatVersion":1,"docs":' . $docs . '}' );
	}

	/**
	 * Lists section configurations that must be refused.
	 *
	 * @return array<string, array{string}>
	 */
	public static function invalid_sections(): array {
		return array(
			'none'       => array( '{"sections":[]}' ),
			'traversal'  => array( '{"sections":[{"title":"A","directory":".."}]}' ),
			'nested'     => array( '{"sections":[{"title":"A","directory":"a/b"}]}' ),
			'owned'      => array( '{"sections":[{"title":"A","directory":"content"}]}' ),
			'twice'      => array( '{"sections":[{"title":"A","directory":"a"},{"title":"B","directory":"a"}]}' ),
			'no title'   => array( '{"sections":[{"directory":"a"}]}' ),
			'other keys' => array( '{"pages":[]}' ),
		);
	}
}
