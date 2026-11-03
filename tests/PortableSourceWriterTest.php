<?php
/**
 * Tests deterministic and atomic portable source directory writing.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\PortableSource\PortableSourceReader;
use Staticberg\PortableSource\PortableSourceWriter;

/**
 * Verifies writer output can be read back without changing source data.
 */
final class PortableSourceWriterTest extends TestCase {
	/**
	 * Temporary test root containing writer outputs.
	 *
	 * @var string
	 */
	private string $temporary_root;

	/**
	 * Creates a unique temporary parent directory for each writer test.
	 */
	protected function setUp(): void {
		$this->temporary_root = sys_get_temp_dir() . '/staticberg-source-writer-' . bin2hex( random_bytes( 8 ) );
		if ( ! mkdir( $this->temporary_root, 0700 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create a private temporary parent for this filesystem unit test.
			$this->fail( 'A temporary source writer test directory could not be created.' );
		}
	}

	/**
	 * Removes only the temporary files created by this test case.
	 */
	protected function tearDown(): void {
		if ( ! is_dir( $this->temporary_root ) ) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $this->temporary_root, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $entry ) {
			if ( $entry->isDir() && ! $entry->isLink() ) {
				rmdir( $entry->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove directories from this test's unique temporary tree.
			} else {
				unlink( $entry->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove files from this test's unique temporary tree.
			}
		}
		rmdir( $this->temporary_root ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove this test's unique temporary root.
	}

	/**
	 * Writes and reads a snapshot with its source-local theme intact.
	 */
	public function test_writes_a_complete_source_tree_that_reads_back_equivalently(): void {
		$fixture_root = dirname( __DIR__ ) . '/fixtures/source';
		$source       = ( new PortableSourceReader() )->read( $fixture_root );
		$destination  = $this->temporary_root . '/source';

		( new PortableSourceWriter() )->write( $destination, $source, $fixture_root . '/themes/reference-theme' );

		$this->assertSame( $source, ( new PortableSourceReader() )->read( $destination ) );
	}

	/**
	 * Rejects duplicate slugs before creating or publishing any output.
	 */
	public function test_rejects_duplicate_content_slugs_without_publishing_output(): void {
		$fixture_root                = dirname( __DIR__ ) . '/fixtures/source';
		$source                      = ( new PortableSourceReader() )->read( $fixture_root );
		$duplicate                   = $source['pages'][0];
		$duplicate['metadata']['id'] = '22222222-2222-4222-8222-222222222222';
		$source['pages'][]           = $duplicate;
		$destination                 = $this->temporary_root . '/rejected-source';

		$this->expectException( \InvalidArgumentException::class );
		try {
			( new PortableSourceWriter() )->write( $destination, $source, $fixture_root . '/themes/reference-theme' );
		} finally {
			$this->assertDirectoryDoesNotExist( $destination );
		}
	}

	/**
	 * Writes and reads optional shared entity metadata without changing its meaning.
	 */
	public function test_round_trips_optional_shared_entities(): void {
		$fixture_root                              = dirname( __DIR__ ) . '/fixtures/source';
		$source                                    = ( new PortableSourceReader() )->read( $fixture_root );
		$source['entities']                        = array(
			'formatVersion' => 1,
			'categories'    => array(
				array(
					'id'   => '22222222-2222-4222-8222-222222222222',
					'name' => 'Documentation',
					'slug' => 'documentation',
				),
			),
		);
		$source['entities']                        = ( new \Staticberg\PortableSource\PortableEntityDocument() )->validate( $source['entities'] );
		$source['pages'][0]['metadata']['termIds'] = array( '22222222-2222-4222-8222-222222222222' );
		$destination                               = $this->temporary_root . '/source-with-entities';

		( new PortableSourceWriter() )->write( $destination, $source, $fixture_root . '/themes/reference-theme' );

		$this->assertSame( $source, ( new PortableSourceReader() )->read( $destination ) );
	}

	/**
	 * Rejects content that references a term absent from the shared entity document.
	 */
	public function test_rejects_dangling_content_term_references(): void {
		$fixture_root                                = dirname( __DIR__ ) . '/fixtures/source';
		$source                                      = ( new PortableSourceReader() )->read( $fixture_root );
		$source['pages'][0]['metadata']['termIds'][] = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
		$destination                                 = $this->temporary_root . '/source-with-dangling-term';

		$this->expectException( \InvalidArgumentException::class );
		try {
			( new PortableSourceWriter() )->write( $destination, $source, $fixture_root . '/themes/reference-theme' );
		} finally {
			$this->assertDirectoryDoesNotExist( $destination );
		}
	}

	/**
	 * Copies referenced public media files and validates their stable metadata references.
	 */
	public function test_round_trips_public_media_and_metadata(): void {
		$fixture_root = dirname( __DIR__ ) . '/fixtures/source';
		$source       = ( new PortableSourceReader() )->read( $fixture_root );
		$public_root  = $this->temporary_root . '/input-public';
		mkdir( $public_root . '/images', 0755, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create test-owned public fixture files.
		file_put_contents( $public_root . '/images/portable.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create a small local fixture asset for source round-trip tests.
		$media_id                    = '44444444-4444-4444-8444-444444444444';
		$source['entities']['media'] = array(
			array(
				'id'      => $media_id,
				'path'    => 'images/portable.svg',
				'altText' => 'Portable image',
				'caption' => 'A source-local SVG.',
			),
		);
		$source['pages'][0]['metadata']['featuredMediaId'] = $media_id;
		$destination                                       = $this->temporary_root . '/source-with-media';

		( new PortableSourceWriter() )->write( $destination, $source, $fixture_root . '/themes/reference-theme', $public_root );

		$round_trip = ( new PortableSourceReader() )->read( $destination );
		$this->assertSame( $source['entities']['media'][0], $round_trip['entities']['media'][0] );
		$this->assertSame( $media_id, $round_trip['pages'][0]['metadata']['featuredMediaId'] );
		$this->assertSame( '<svg xmlns="http://www.w3.org/2000/svg"></svg>', file_get_contents( $destination . '/public/images/portable.svg' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a test-owned local source fixture, not a remote URL.
	}

	/**
	 * Writes and reads the optional shared dependency lock without dropping resolutions.
	 */
	public function test_round_trips_dependency_lock(): void {
		$fixture_root           = dirname( __DIR__ ) . '/fixtures/source';
		$source                 = ( new PortableSourceReader() )->read( $fixture_root );
		$source['dependencies'] = array(
			'formatVersion'     => 1,
			'wordpressVersion'  => '6.8.3',
			'phpVersion'        => '8.4.13',
			'staticbergVersion' => '1.2.0',
			'buildEnvironment'  => 'staticberg/wp-build:2026.10.1',
			'plugins'           => array(
				array(
					'slug'    => 'example-plugin',
					'version' => '1.4.2',
				),
			),
		);
		$destination            = $this->temporary_root . '/source-with-lock';

		( new PortableSourceWriter() )->write( $destination, $source, $fixture_root . '/themes/reference-theme' );

		$this->assertSame( $source['dependencies'], ( new PortableSourceReader() )->read( $destination )['dependencies'] );
	}

	/**
	 * Writes and reads the portable global-style/template/part/navigation files.
	 */
	public function test_round_trips_theme_customizations(): void {
		$fixture_root                  = dirname( __DIR__ ) . '/fixtures/source';
		$source                        = ( new PortableSourceReader() )->read( $fixture_root );
		$source['themeCustomizations'] = array(
			'globalStyles' => array(
				'version' => 3,
				'styles'  => array( 'color' => array( 'text' => '#123456' ) ),
			),
			'templates'    => array( 'single' => '<!-- wp:paragraph /-->' ),
			'parts'        => array( 'header' => '<!-- wp:site-title /-->' ),
			'navigation'   => array(
				'formatVersion' => 1,
				'menus'         => array(),
			),
		);
		$destination                   = $this->temporary_root . '/source-with-customizations';

		( new PortableSourceWriter() )->write( $destination, $source, $fixture_root . '/themes/reference-theme' );

		$this->assertSame( $source['themeCustomizations'], ( new PortableSourceReader() )->read( $destination )['themeCustomizations'] );
	}
}
