<?php
/**
 * Tests for custom field values in portable source.
 *
 * @package Staticberg
 */

namespace Staticberg\Tests\Source;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Staticberg\Source\ContentDocument;
use Staticberg\Source\CustomFields;
use Staticberg\Source\SourceException;

/**
 * Covers value types, text inside values, and the frontmatter that holds them.
 */
final class CustomFieldsTest extends TestCase {
	/**
	 * Stored text is written as its registered type only when it would be stored the same again.
	 */
	public function test_types_values_that_round_trip(): void {
		$this->assertSame( 12, CustomFields::typed( '12', 'integer' ) );
		$this->assertSame( '012', CustomFields::typed( '012', 'integer' ) );
		$this->assertSame( 12.5, CustomFields::typed( '12.5', 'number' ) );
		$this->assertSame( '12.50', CustomFields::typed( '12.50', 'number' ) );
		$this->assertTrue( CustomFields::typed( '1', 'boolean' ) );
		$this->assertFalse( CustomFields::typed( '', 'boolean' ) );
		$this->assertSame( '0', CustomFields::typed( '0', 'boolean' ) );
		$this->assertSame( '1', CustomFields::typed( '1', 'string' ) );
	}

	/**
	 * A string field takes only text, so an unquoted date in hand-written source is reported.
	 */
	public function test_accepts_values_of_the_registered_type(): void {
		$this->assertTrue( CustomFields::accepts( 'string', 'a' ) );
		$this->assertFalse( CustomFields::accepts( 'string', 1798761600 ) );
		$this->assertFalse( CustomFields::accepts( 'integer', 1.5 ) );
		$this->assertTrue( CustomFields::accepts( 'number', 12 ) );
		$this->assertFalse( CustomFields::accepts( 'boolean', array() ) );
		$this->assertTrue( CustomFields::accepts( 'array', array( 'a' ) ) );
		$this->assertFalse( CustomFields::accepts( 'object', 1 ) );
		$this->assertFalse( CustomFields::accepts( 'array', array( array( new \stdClass() ) ) ) );
	}

	/**
	 * Text is changed in lists, groups, and JSON stored as text, whose slashes WordPress escapes.
	 */
	public function test_changes_text_at_any_depth(): void {
		$change = static fn( string $text ): string => str_replace( 'https://author.test', '', $text );

		$this->assertSame(
			array( 'links' => array( '/a', 3, true ) ),
			CustomFields::map_text( array( 'links' => array( 'https://author.test/a', 3, true ) ), $change )
		);
		$this->assertSame(
			'[{"id":"a1","content":"<a href=\"/about/\">é</a>","extra":{}}]',
			CustomFields::map_text( '[{"id":"a1","content":"<a href=\"https:\/\/author.test\/about\/\">\u00e9<\/a>","extra":{}}]', $change )
		);
	}

	/**
	 * Text that nothing changes keeps its bytes, JSON or not.
	 *
	 * @param string $value Stored text.
	 */
	#[DataProvider( 'unchanged_text' )]
	public function test_keeps_unchanged_text( string $value ): void {
		$this->assertSame( $value, CustomFields::map_text( $value, static fn( string $text ): string => $text ) );
	}

	/**
	 * Supplies text that looks like, or is, JSON.
	 *
	 * @return array<string, array{string}>
	 */
	public static function unchanged_text(): array {
		return array(
			'spaced JSON' => array( '{ "url": "a\/b", "empty": {} }' ),
			'not JSON'    => array( '{not JSON' ),
			'shortcode'   => array( '[gallery]' ),
			'JSON scalar' => array( '"quoted"' ),
			'empty'       => array( '' ),
		);
	}

	/**
	 * Field values survive writing and reading a file, whatever their type.
	 */
	public function test_document_round_trips_fields(): void {
		$meta     = array(
			'author'    => 'Ursula Vale',
			'price'     => 12.5,
			'pages'     => 320,
			'in_stock'  => false,
			'empty'     => '',
			'notes'     => "  Two lines,\nand a trailing break.\n",
			'footnotes' => '[{"id":"a1","content":"---"}]',
			'date'      => '2027-01-01',
			'awards'    => array( 'gold', 'silver' ),
			'shelf'     => array(
				'row'  => 2,
				'tags' => array(),
			),
		);
		$document = new ContentDocument( 'book', 'a-book', 'A book', '2027-01-01T00:00:00Z', '', array(), array(), '', '', 0, '<p>Body</p>', meta: $meta );
		$file     = $document->serialize();

		$this->assertSame( $meta, ContentDocument::parse( 'book', 'a-book', $file )->meta );
		$this->assertSame( $file, ContentDocument::parse( 'book', 'a-book', $file )->serialize() );
		$this->assertStringContainsString( "\n  price: 12.5\n", $file );
	}

	/**
	 * A field without a value, or a list instead of names, is reported.
	 *
	 * @param string $meta Frontmatter lines.
	 */
	#[DataProvider( 'invalid_fields' )]
	public function test_rejects_invalid_fields( string $meta ): void {
		$this->expectException( SourceException::class );

		ContentDocument::parse( 'post', 'a', "---\ntitle: A\ndate: '2027-01-01T00:00:00Z'\n{$meta}\n---\n\nBody\n" );
	}

	/**
	 * Supplies malformed `meta` values.
	 *
	 * @return array<string, array{string}>
	 */
	public static function invalid_fields(): array {
		return array(
			'no value' => array( "meta:\n  price:" ),
			'list'     => array( 'meta: [a, b]' ),
			'text'     => array( 'meta: price' ),
		);
	}
}
