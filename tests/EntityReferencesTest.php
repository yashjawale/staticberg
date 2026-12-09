<?php
/**
 * Tests conversion of references to other entities in block markup.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\Source\EntityReferences;

/**
 * Verifies database IDs become portable references and back without touching anything else.
 */
final class EntityReferencesTest extends TestCase {
	/**
	 * Source keys by kind and database ID, as export builds them.
	 *
	 * @var array<string, array<int, string>>
	 */
	private const MAPS = array(
		'pattern'    => array( 12 => 'hero' ),
		'navigation' => array( 4 => 'main-menu' ),
		'page'       => array( 7 => 'docs/install' ),
		'post'       => array( 9 => 'hello' ),
		'category'   => array( 3 => '日本語' ),
		'tag'        => array( 5 => 'php' ),
	);

	/**
	 * Converts every supported reference to a kind and key, and back to the same IDs.
	 */
	public function test_round_trips_every_kind(): void {
		$content = '<!-- wp:block {"ref":12} /--><!-- wp:navigation {"ref":4,"overlayMenu":"never"} /-->'
			. '<!-- wp:page-list {"parentPageID":7} /-->'
			. '<!-- wp:navigation-link {"label":"Docs","type":"page","id":7,"url":"/docs/","kind":"post-type"} /-->'
			. '<!-- wp:navigation-submenu {"label":"Hi","type":"post","id":9,"url":"/hello/","kind":"post-type"} --><!-- /wp:navigation-submenu -->'
			. '<!-- wp:navigation-link {"label":"JP","type":"category","id":3,"url":"/c/","kind":"taxonomy"} /-->'
			. '<!-- wp:navigation-link {"label":"PHP","type":"tag","id":5,"url":"/t/","kind":"taxonomy"} /-->';

		$portable = EntityReferences::to_portable( $content, self::MAPS );

		$this->assertStringContainsString( '"ref":"pattern:hero"', $portable );
		$this->assertStringContainsString( '"ref":"navigation:main-menu","overlayMenu":"never"', $portable );
		$this->assertStringContainsString( '"parentPageID":"page:docs/install"', $portable );
		$this->assertStringContainsString( '"id":"post:hello"', $portable );
		$this->assertStringContainsString( '"id":"category:日本語"', $portable );
		$this->assertSame( array(), EntityReferences::find_ids( $portable ) );
		// The page is referenced twice but listed once.
		$this->assertCount( 6, EntityReferences::find_portable( $portable ) );

		$ids = array();
		foreach ( self::MAPS as $kind => $keys ) {
			foreach ( $keys as $id => $key ) {
				$ids[ $kind . ':' . $key ] = $id;
			}
		}
		$this->assertSame( $content, EntityReferences::to_wordpress( $portable, $ids ) );
	}

	/**
	 * Finds IDs only in attributes known to hold one, so unrelated numbers and blocks are untouched.
	 */
	public function test_ignores_unrelated_blocks_and_values(): void {
		$content = '<!-- wp:paragraph {"ref":12,"id":7} --><p>"ref":12</p><!-- /wp:paragraph --><!-- wp:navigation-link {"label":"Home","url":"/","kind":"custom"} /-->'
			. '<!-- wp:navigation-link {"label":"Zero","type":"page","id":0,"kind":"post-type"} /-->';

		$this->assertSame( array(), EntityReferences::find_ids( $content ) );
		$this->assertSame( $content, EntityReferences::to_portable( $content, self::MAPS ) );
		$this->assertSame( array(), EntityReferences::find_unsupported( $content ) );
	}

	/**
	 * Reports each reference once, in document order, with the kind a link's type implies.
	 */
	public function test_finds_unique_ids_in_order(): void {
		$content = '<!-- wp:block {"ref":12} /--><!-- wp:navigation {"ref":4} /--><!-- wp:block {"ref":12} /-->';

		$this->assertSame(
			array(
				array(
					'kind' => 'pattern',
					'id'   => 12,
				),
				array(
					'kind' => 'navigation',
					'id'   => 4,
				),
			),
			EntityReferences::find_ids( $content )
		);
	}

	/**
	 * Leaves an ID that is not exported unchanged so the caller can report it.
	 */
	public function test_leaves_unknown_ids_unchanged(): void {
		$content = '<!-- wp:block {"ref":99} /-->';

		$this->assertSame( $content, EntityReferences::to_portable( $content, self::MAPS ) );

		$unknown = '<!-- wp:block {"ref":"pattern:nope"} /-->';
		$this->assertSame( $unknown, EntityReferences::to_wordpress( $unknown, array( 'pattern:hero' => 1 ) ) );
	}

	/**
	 * Flags menu links to items that are neither pages, posts, nor terms.
	 */
	public function test_reports_links_to_other_post_types(): void {
		$content = '<!-- wp:navigation-link {"label":"Shop","type":"product","id":9,"url":"/shop/","kind":"post-type"} /-->';

		$this->assertSame(
			array(
				array(
					'block' => 'core/navigation-link',
					'key'   => 'id',
				),
			),
			EntityReferences::find_unsupported( $content )
		);
		$this->assertSame( array(), EntityReferences::find_ids( $content ) );
	}

	/**
	 * Does not mistake text that merely starts with a kind for a reference.
	 */
	public function test_requires_a_known_kind_and_a_key(): void {
		$this->assertSame( array(), EntityReferences::find_portable( '<!-- wp:block {"ref":"unknown:x"} /--><!-- wp:block {"ref":"pattern:"} /-->' ) );
	}
}
