<?php
/**
 * Tests validation and deterministic serialization of shared source entities.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Staticberg\PortableSource\PortableEntityDocument;

/**
 * Verifies portable taxonomy identity and hierarchy rules.
 */
final class PortableEntityDocumentTest extends TestCase {
	/**
	 * Accepts stable categories and tags with an in-source category parent.
	 */
	public function test_validates_categories_and_tags_with_stable_references(): void {
		$entities = array(
			'formatVersion' => 1,
			'categories'    => array(
				array(
					'id'   => '11111111-1111-4111-8111-111111111111',
					'name' => 'Parent',
					'slug' => 'parent',
				),
				array(
					'id'       => '22222222-2222-4222-8222-222222222222',
					'name'     => 'Child',
					'slug'     => 'child',
					'parentId' => '11111111-1111-4111-8111-111111111111',
				),
			),
			'tags'          => array(
				array(
					'id'   => '33333333-3333-4333-8333-333333333333',
					'name' => 'News',
					'slug' => 'news',
				),
			),
		);

		$validated = ( new PortableEntityDocument() )->validate( $entities );
		$this->assertSame( '11111111-1111-4111-8111-111111111111', $validated['categories'][0]['parentId'] );
		$this->assertSame( $validated, ( new PortableEntityDocument() )->validate( $validated ) );
	}

	/**
	 * Serializes entity lists in deterministic slug order and reads without WordPress bootstrap.
	 */
	public function test_serializes_entity_records_deterministically(): void {
		$entities = array(
			'formatVersion' => 1,
			'tags'          => array(
				array(
					'id'   => '22222222-2222-4222-8222-222222222222',
					'name' => 'Zulu',
					'slug' => 'zulu',
				),
				array(
					'id'   => '11111111-1111-4111-8111-111111111111',
					'name' => 'Alpha',
					'slug' => 'alpha',
				),
			),
		);

		$document = new PortableEntityDocument();
		$encoded  = $document->serialize( $entities );
		$this->assertLessThan( strpos( $encoded, 'zulu' ), strpos( $encoded, 'alpha' ) );
		$this->assertStringNotContainsString( '"categories"', $encoded );
		$this->assertStringNotContainsString( '"media"', $encoded );
		$this->assertSame( 'Alpha', $document->validate( json_decode( $encoded, true, 512, JSON_THROW_ON_ERROR ) )['tags'][0]['name'] );
	}

	/** Accepts distinct non-ASCII media paths without ASCII-only case folding them into collisions. */
	public function test_accepts_distinct_unicode_media_paths(): void {
		$entities = array(
			'formatVersion' => 1,
			'media'         => array(
				array(
					'id'   => '11111111-1111-4111-8111-111111111111',
					'path' => 'images/東京.png',
				),
				array(
					'id'   => '22222222-2222-4222-8222-222222222222',
					'path' => 'images/京都.png',
				),
			),
		);

		$validated = ( new PortableEntityDocument() )->validate( $entities );
		$this->assertCount( 2, $validated['media'] );
		$this->assertContains( 'images/東京.png', array_column( $validated['media'], 'path' ) );
	}

	/**
	 * Rejects unsafe public paths and duplicate media file references.
	 *
	 * @dataProvider invalid_media_entities
	 * @param array<string, mixed> $entities Invalid media entity document.
	 */
	#[DataProvider( 'invalid_media_entities' )]
	public function test_rejects_unsafe_media_records( array $entities ): void {
		$this->expectException( \InvalidArgumentException::class );
		( new PortableEntityDocument() )->validate( $entities );
	}

	/**
	 * Keeps the checked-in media schema aligned with the runtime-supported fields.
	 */
	public function test_media_schema_matches_runtime_contract(): void {
		$schema_json     = file_get_contents( dirname( __DIR__ ) . '/schemas/media.schema.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the local checked-in schema, not a remote URL.
		$schema          = json_decode( $schema_json, true, 512, JSON_THROW_ON_ERROR );
		$entities_json   = file_get_contents( dirname( __DIR__ ) . '/schemas/taxonomies.schema.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the local checked-in schema, not a remote URL.
		$entities_schema = json_decode( $entities_json, true, 512, JSON_THROW_ON_ERROR );

		$this->assertSame( array( 'formatVersion', 'id', 'altText', 'caption', 'description' ), array_keys( $schema['properties'] ) );
		$this->assertSame( array( 'formatVersion', 'id' ), $schema['required'] );
		$this->assertArrayNotHasKey( 'media', $entities_schema['properties'] );
	}

	/**
	 * Supplies unsafe media entity documents.
	 *
	 * @return array<string, array{array<string, mixed>}> Invalid media documents.
	 */
	public static function invalid_media_entities(): array {
		$media = array(
			'id'   => '11111111-1111-4111-8111-111111111111',
			'path' => 'images/photo.webp',
		);
		return array(
			'parent traversal' => array(
				array(
					'formatVersion' => 1,
					'media'         => array( array_merge( $media, array( 'path' => '../private.jpg' ) ) ),
				),
			),
			'duplicate paths'  => array(
				array(
					'formatVersion' => 1,
					'media'         => array(
						$media,
						array_merge( $media, array( 'id' => '22222222-2222-4222-8222-222222222222' ) ),
					),
				),
			),
		);
	}

	/**
	 * Rejects cross-collection duplicate IDs and cyclic category parents.
	 *
	 * @param array<string, mixed> $entities Invalid entity document.
	 */
	#[DataProvider( 'invalid_entities' )]
	public function test_rejects_ambiguous_entities( array $entities ): void {
		$this->expectException( \InvalidArgumentException::class );
		( new PortableEntityDocument() )->validate( $entities );
	}

	/**
	 * Supplies invalid entity configurations.
	 *
	 * @return array<string, array{array<string, mixed>}> Invalid entity documents.
	 */
	public static function invalid_entities(): array {
		$first  = array(
			'id'   => '11111111-1111-4111-8111-111111111111',
			'name' => 'First',
			'slug' => 'first',
		);
		$second = array(
			'id'   => '22222222-2222-4222-8222-222222222222',
			'name' => 'Second',
			'slug' => 'second',
		);
		return array(
			'empty'                           => array( array( 'formatVersion' => 1 ) ),
			'duplicate id across collections' => array(
				array(
					'formatVersion' => 1,
					'categories'    => array( $first ),
					'tags'          => array( $first ),
				),
			),
			'category cycle'                  => array(
				array(
					'formatVersion' => 1,
					'categories'    => array(
						array_merge( $first, array( 'parentId' => $second['id'] ) ),
						array_merge( $second, array( 'parentId' => $first['id'] ) ),
					),
				),
			),
		);
	}
}
