<?php
/**
 * Markdown section discovery tests.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Staticberg\Source\DocsReader;
use Staticberg\Source\DocsSource;
use Staticberg\Source\SourceException;
use Staticberg\Source\SourceReader;

require_once __DIR__ . '/class-sourcefilestestcase.php';

/**
 * Covers which files become pages, their order, and the collisions that stop a build.
 */
final class DocsReaderTest extends SourceFilesTestCase {
	/**
	 * Reads the sections of the test directory.
	 *
	 * @return DocsSource Documents found.
	 */
	private function read(): DocsSource {
		return ( new DocsReader() )->read(
			$this->directory,
			array(
				array(
					'title'     => 'Guide',
					'directory' => 'guide',
				),
				array(
					'title'     => 'Api',
					'directory' => 'api',
				),
			)
		);
	}

	/**
	 * Writes the smallest valid pair of sections.
	 */
	private function put_sections(): void {
		$this->put( 'guide/index.md', "---\n---\n" );
		$this->put( 'api/index.md', "---\ntitle: The API\n---\n" );
	}

	/**
	 * Sections keep their order, siblings follow `order` then filename, and only used images are kept.
	 */
	public function test_orders_documents_and_collects_used_images(): void {
		$this->put_sections();
		$this->put( 'guide/a.md', "---\ntitle: A\n---\n![x](../public/images/used.png)\n" );
		$this->put( 'guide/b.md', "---\ntitle: B\n---\n" );
		$this->put( 'guide/c.md', "---\ntitle: C\norder: 1\n---\n" );
		$this->put( 'guide/deep/index.md', "---\ntitle: Deep\norder: 2\n---\n" );
		$this->put( 'guide/notes.txt', 'ignored' );
		$this->put( 'guide/.hidden.md', 'ignored' );
		$this->put( 'public/images/used.png', 'png' );
		$this->put( 'public/images/unused.png', 'png' );

		$docs   = $this->read();
		$orders = array();
		foreach ( $docs->documents as $file => $document ) {
			$orders[ $file ] = array( $document->title, $document->order );
		}

		$this->assertSame(
			array(
				'api/index.md'        => array( 'The API', 2 ),
				'guide/index.md'      => array( 'Guide', 1 ),
				'guide/a.md'          => array( 'A', 3 ),
				'guide/b.md'          => array( 'B', 4 ),
				'guide/c.md'          => array( 'C', 1 ),
				'guide/deep/index.md' => array( 'Deep', 2 ),
			),
			$orders
		);
		$this->assertSame( array( 'public/images/used.png' ), array_keys( $docs->images ) );
	}

	/**
	 * The menu follows page order, labels sections by their configured title, and drops hidden subtrees.
	 */
	public function test_arranges_the_menu(): void {
		$this->put( 'guide/index.md', "---\ntitle: Welcome to the guide\n---\n" );
		$this->put( 'api/index.md', "---\n---\n" );
		$this->put( 'guide/b.md', "---\ntitle: B\norder: 1\n---\n" );
		$this->put( 'guide/a.md', "---\ntitle: A\nnavLabel: First letter\n---\n" );
		$this->put( 'guide/secret/index.md', "---\ntitle: Secret\nvisibility: hidden\n---\n" );
		$this->put( 'guide/secret/child.md', "---\ntitle: Child\n---\n" );

		$labels = static function ( array $items ) use ( &$labels ): array {
			$result = array();
			foreach ( $items as $item ) {
				$result[ $item['document']->label() ] = $labels( $item['children'] );
			}

			return $result;
		};

		$this->assertSame(
			array(
				'Guide' => array(
					'B'            => array(),
					'First letter' => array(),
				),
				'Api'   => array(),
			),
			$labels( $this->read()->menu() )
		);
	}

	/**
	 * Missing landing pages, shared addresses, and misspelled extensions are refused.
	 *
	 * @param string $file Extra file that makes the sections invalid.
	 * @param string $code Expected error code.
	 */
	#[DataProvider( 'invalid_trees' )]
	public function test_rejects_invalid_trees( string $file, string $code ): void {
		$this->put_sections();
		$this->put( 'guide/a.md', "---\ntitle: A\n---\n" );
		$this->put( $file, "---\ntitle: X\n---\n" );

		try {
			$this->read();
			$this->fail( 'The sections must be rejected.' );
		} catch ( SourceException $exception ) {
			$this->assertSame( $code, $exception->get_error_code() );
		}
	}

	/**
	 * Lists files that must not be accepted beside a valid pair of sections.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function invalid_trees(): array {
		return array(
			'folder without landing page' => array( 'guide/deep/b.md', 'missing_reference' ),
			'same address'                => array( 'guide/a/index.md', 'path_collision' ),
			'other extension'             => array( 'guide/b.markdown', 'unsupported_file' ),
		);
	}

	/**
	 * A configured folder must exist and have a landing page.
	 */
	public function test_requires_each_section_landing_page(): void {
		$this->put( 'guide/index.md', "---\n---\n" );
		$this->expectException( SourceException::class );

		$this->read();
	}

	/**
	 * Gutenberg pages cannot take an address a section owns.
	 */
	public function test_rejects_a_page_inside_a_section(): void {
		$this->put_sections();
		$this->put( '.staticberg/site.json', '{"formatVersion":1,"theme":{"source":"wordpress.org","slug":"twentytwentyfive","version":"1.5"},"docs":{"sections":[{"title":"Guide","directory":"guide"}]}}' );
		$this->put( 'content/pages/guide.html', "---\ntitle: Guide\ndate: \"2026-01-01T00:00:00Z\"\n---\n\n<!-- wp:paragraph -->\n<p>x</p>\n<!-- /wp:paragraph -->\n" );

		try {
			( new SourceReader() )->read( $this->directory );
			$this->fail( 'The page must collide with the section.' );
		} catch ( SourceException $exception ) {
			$this->assertSame( 'path_collision', $exception->get_error_code() );
			$this->assertSame( 'content/pages/guide.html', $exception->get_source_path() );
		}
	}
}
