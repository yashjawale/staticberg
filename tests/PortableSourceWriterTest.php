<?php
/**
 * Tests deterministic and atomic portable source directory writing.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\PortableSourceReader;
use Staticberg\PortableSourceWriter;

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
		$source['entities']                        = ( new \Staticberg\PortableEntityDocument() )->validate( $source['entities'] );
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
}
