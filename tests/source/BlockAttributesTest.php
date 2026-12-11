<?php
/**
 * Tests editing one attribute of a block delimiter's JSON.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\Source\BlockAttributes;

/**
 * Verifies only the edited attribute changes, encoded as WordPress encodes block attributes.
 */
final class BlockAttributesTest extends TestCase {
	/**
	 * Locates a top-level value past strings and nested values that contain delimiters.
	 */
	public function test_finds_top_level_values(): void {
		$attrs = '{ "a" : "x\"}],\\\\" , "nested":{"key":[1,{"key":2}]}, "key" : [3, 4] }';

		$span = BlockAttributes::value_span( $attrs, 'key' );

		$this->assertNotNull( $span );
		$this->assertSame( '[3, 4]', substr( $attrs, $span[0], $span[1] ) );
		$this->assertNull( BlockAttributes::value_span( $attrs, 'missing' ) );
		// As in json_decode(), the last of two equal keys wins.
		$span = BlockAttributes::value_span( '{"k":1,"k":true}', 'k' );
		$this->assertSame( array( 11, 4 ), $span );
	}

	/**
	 * Gives up on malformed JSON rather than guessing.
	 */
	public function test_rejects_malformed_json(): void {
		foreach ( array( '', '[1]', '{"k"', '{"k":', '{"k":"open}', '{"k":[1,2}', '{k:1}' ) as $attrs ) {
			$this->assertNull( BlockAttributes::value_span( $attrs, 'k' ), $attrs );
		}
	}

	/**
	 * Re-encodes only the edited attribute, keeping empty objects and every other byte.
	 */
	public function test_sets_nested_values(): void {
		$attrs = '{"before":"a\u003cb", "query":{"ids":[1,2],"empty":{},"list":[]} ,"after":1.50}';

		$edited = BlockAttributes::set(
			$attrs,
			'query',
			array(
				array(
					'path'  => array( 'ids', 1 ),
					'value' => 'tag:x--y<z>&"q"/日本',
				),
				array(
					'path'  => array( 'missing', 0 ),
					'value' => 'ignored',
				),
			)
		);

		$this->assertSame( '{"before":"a\u003cb", "query":{"ids":[1,"tag:x\u002d\u002dy\u003cz\u003e\u0026\u0022q\u0022/日本"],"empty":{},"list":[]} ,"after":1.50}', $edited );
		$this->assertSame( 'tag:x--y<z>&"q"/日本', json_decode( $edited, true )['query']['ids'][1] );
		$this->assertSame(
			'{"k":"v"}',
			BlockAttributes::set(
				'{"k":1}',
				'k',
				array(
					array(
						'path'  => array(),
						'value' => 'v',
					),
				)
			)
		);
		$this->assertSame(
			'{"k":1}',
			BlockAttributes::set(
				'{"k":1}',
				'other',
				array(
					array(
						'path'  => array(),
						'value' => 'v',
					),
				)
			)
		);
	}
}
