<?php
/**
 * Tests portable synced and unsynced pattern document validation.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Staticberg\PortableSource\PortablePatternDocument;

/**
 * Verifies pattern identities, synchronization modes, and references.
 */
final class PortablePatternDocumentTest extends TestCase {
	/**
	 * Accepts synced, unsynced, and partially synced pattern definitions.
	 *
	 * @param string $status Pattern synchronization status.
	 * @dataProvider pattern_sync_statuses
	 */
	#[DataProvider( 'pattern_sync_statuses' )]
	public function test_accepts_supported_sync_statuses( string $status ): void {
		$document = $this->document( $status );
		self::assertSame( $status, ( new PortablePatternDocument() )->validate( $document )['patterns'][0]['syncStatus'] );
	}

	/**
	 * Preserves categories in portable pattern documents.
	 */
	public function test_preserves_pattern_category_names_and_slugs(): void {
		$document                              = $this->document( 'synced' );
		$document['patterns'][0]['categories'] = array(
			array(
				'slug' => 'featured-layouts',
				'name' => 'Featured layouts',
			),
		);
		$normalized                            = ( new PortablePatternDocument() )->validate( $document );
		self::assertSame( 'Featured layouts', $normalized['patterns'][0]['categories'][0]['name'] );
	}

	/**
	 * Preserves optional portable pattern descriptions.
	 */
	public function test_preserves_pattern_description(): void {
		$document                               = $this->document( 'synced' );
		$document['patterns'][0]['description'] = 'A reusable feature banner.';
		$normalized                             = ( new PortablePatternDocument() )->validate( $document );
		self::assertSame( 'A reusable feature banner.', $normalized['patterns'][0]['description'] );
	}

	/**
	 * Rejects invalid sync modes, duplicate identities, and dangling pattern references.
	 *
	 * @param array<string, mixed> $document Candidate pattern document.
	 * @dataProvider invalid_documents
	 */
	#[DataProvider( 'invalid_documents' )]
	public function test_rejects_unsupported_or_dangling_patterns( array $document ): void {
		$this->expectException( \InvalidArgumentException::class );
		( new PortablePatternDocument() )->validate( $document );
	}

	/**
	 * Supplies supported WordPress sync states.
	 *
	 * @return array<string, array{string}> Test cases.
	 */
	public static function pattern_sync_statuses(): array {
		return array(
			'synced'   => array( 'synced' ),
			'unsynced' => array( 'unsynced' ),
			'partial'  => array( 'partial' ),
		);
	}

	/**
	 * Supplies malformed pattern documents.
	 *
	 * @return array<string, array{array<string, mixed>}> Test cases.
	 */
	public static function invalid_documents(): array {
		$duplicate = self::pattern( 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'same', 'synced', '' );
		return array(
			'unsupported sync status' => array( self::document( 'theme' ) ),
			'dangling reference'      => array( self::document( 'synced', 'staticberg-pattern://bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb' ) ),
			'direct recursion'        => array( self::document( 'synced', 'staticberg-pattern://aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa' ) ),
			'duplicate UUID'          => array(
				array(
					'formatVersion' => 1,
					'patterns'      => array( $duplicate, $duplicate ),
				),
			),
			'duplicate category slug' => array( self::document_with_duplicate_categories() ),
		);
	}

	/**
	 * Builds a document with duplicate pattern category slugs.
	 *
	 * @return array<string, mixed> Invalid document.
	 */
	private static function document_with_duplicate_categories(): array {
		$document                              = self::document( 'synced' );
		$document['patterns'][0]['categories'] = array(
			array(
				'slug' => 'featured',
				'name' => 'Featured',
			),
			array(
				'slug' => 'featured',
				'name' => 'Highlights',
			),
		);
		return $document;
	}

	/**
	 * Builds a one-pattern source document.
	 *
	 * @param string $status Pattern sync status.
	 * @param string $content Portable Gutenberg markup.
	 * @return array<string, mixed> Source document.
	 */
	private static function document( string $status, string $content = '' ): array {
		return array(
			'formatVersion' => 1,
			'patterns'      => array( self::pattern( 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'example-pattern', $status, $content ) ),
		);
	}

	/**
	 * Builds one portable pattern object.
	 *
	 * @param string $id Pattern UUID.
	 * @param string $slug Pattern slug.
	 * @param string $status Sync state.
	 * @param string $content Block markup.
	 * @return array<string, string> Pattern record.
	 */
	private static function pattern( string $id, string $slug, string $status, string $content ): array {
		return array(
			'id'         => $id,
			'slug'       => $slug,
			'title'      => 'Example pattern',
			'syncStatus' => $status,
			'content'    => $content,
		);
	}
}
