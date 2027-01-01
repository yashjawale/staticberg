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
	 * Converts IDs nested in lists and objects, re-encoding only the attribute that holds them.
	 */
	public function test_round_trips_nested_ids(): void {
		$content = '<!-- wp:latest-posts {"postsToShow":3,"categories":[{"id":3,"value":"Q\u0026A \u003cb\u003e"},{"id":"5","value":"PHP"}]} /-->'
			. '<!-- wp:latest-posts {"categories":"3"} /-->'
			. '<!-- wp:query {"queryId":1, "query":{"perPage":3,"postType":"page","exclude":[7],"parents":[7],"search":"a\u003cb","taxQuery":{"include":{"category":[3]},"exclude":{"post_tag":[5]}},"tagIds":[5]}} --><!-- /wp:query -->'
			. '<!-- wp:query {"query":{"exclude":[9],"categoryIds":[3],"taxQuery":{"category":[3],"post_tag":[]},"inherit":false,"empty":{}}} --><!-- /wp:query -->';
		$maps    = self::MAPS;
		// A second category, whose ID is written as a digit string; WordPress casts it, so it is an ID too.
		$maps['category'][5] = 'php-cat';

		$portable = EntityReferences::to_portable( $content, $maps );

		$this->assertStringContainsString( '"categories":[{"id":"category:日本語","value":"Q\u0026A \u003cb\u003e"},{"id":"category:php-cat","value":"PHP"}]', $portable );
		$this->assertStringContainsString( '{"categories":"category:日本語"}', $portable );
		// Only `query` was re-encoded, so the space after "queryId":1, is kept.
		$this->assertStringContainsString( '{"queryId":1, "query":{"perPage":3,"postType":"page","exclude":["page:docs/install"],"parents":["page:docs/install"],"search":"a\u003cb","taxQuery":{"include":{"category":["category:日本語"]},"exclude":{"post_tag":["tag:php"]}},"tagIds":["tag:php"]}}', $portable );
		$this->assertStringContainsString( '"exclude":["post:hello"],"categoryIds":["category:日本語"],"taxQuery":{"category":["category:日本語"],"post_tag":[]},"inherit":false,"empty":{}', $portable );
		$this->assertSame( array(), EntityReferences::find_ids( $portable ) );
		$this->assertSame( array( 'category:日本語', 'category:php-cat', 'page:docs/install', 'tag:php', 'post:hello' ), EntityReferences::find_portable( $portable ) );

		$restored = EntityReferences::to_wordpress(
			$portable,
			array(
				'category:日本語'      => 3,
				'category:php-cat'  => 5,
				'page:docs/install' => 7,
				'tag:php'           => 5,
				'post:hello'        => 9,
			)
		);
		// The digit string comes back as a number, except the legacy single category, which WordPress needs as a string.
		$this->assertSame( str_replace( '{"id":"5","value":"PHP"}', '{"id":5,"value":"PHP"}', $content ), $restored );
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
	 * Names a menu link to a documentation page by its path, keeping its post type.
	 */
	public function test_round_trips_documentation_links(): void {
		$content  = '<!-- wp:navigation-link {"label":"Docs","type":"staticberg_doc","id":7,"url":"/docs/","kind":"post-type"} /-->';
		$portable = EntityReferences::to_portable( $content, self::MAPS );

		$this->assertStringContainsString( '"type":"staticberg_doc","id":"page:docs/install"', $portable );
		$this->assertSame( array(), EntityReferences::find_unsupported( $content ) );
		$this->assertSame( $content, EntityReferences::to_wordpress( $portable, array( 'page:docs/install' => 7 ) ) );
	}

	/**
	 * Names custom post type items and custom taxonomy terms after their type or taxonomy, and back.
	 */
	public function test_round_trips_custom_types_and_taxonomies(): void {
		$content = '<!-- wp:navigation-link {"label":"Dune","type":"book","id":21,"url":"/book/dune/","kind":"post-type"} /-->'
			. '<!-- wp:navigation-link {"label":"Sci-fi","type":"genre","id":31,"url":"/genre/sci-fi/","kind":"taxonomy"} /-->'
			. '<!-- wp:query {"query":{"postType":"book","exclude":[21],"parents":[22],"taxQuery":{"include":{"genre":[31]},"exclude":{"category":[3]}}}} --><!-- /wp:query -->';
		$maps    = array(
			'type.book'  => array(
				21 => 'dune',
				22 => 'series/one',
			),
			'term.genre' => array( 31 => 'sci-fi' ),
		) + self::MAPS;

		$portable = EntityReferences::to_portable( $content, $maps );

		$this->assertStringContainsString( '"type":"book","id":"type.book:dune"', $portable );
		$this->assertStringContainsString( '"id":"term.genre:sci-fi"', $portable );
		$this->assertStringContainsString( '"exclude":["type.book:dune"],"parents":["type.book:series/one"],"taxQuery":{"include":{"genre":["term.genre:sci-fi"]},"exclude":{"category":["category:日本語"]}}', $portable );
		$this->assertSame( array( 'type.book:dune', 'term.genre:sci-fi', 'type.book:series/one', 'category:日本語' ), EntityReferences::find_portable( $portable ) );
		$this->assertSame(
			$content,
			EntityReferences::to_wordpress(
				$portable,
				array(
					'type.book:dune'       => 21,
					'type.book:series/one' => 22,
					'term.genre:sci-fi'    => 31,
					'category:日本語'         => 3,
				)
			)
		);
		$this->assertSame( 'book', EntityReferences::name_of( 'type.book' ) );
		$this->assertSame( 'page', EntityReferences::name_of( 'page' ) );
	}

	/**
	 * Names the terms a Terms Query block is limited to, whose IDs would be other terms on a rebuilt site.
	 */
	public function test_round_trips_terms_query_terms(): void {
		$content = '<!-- wp:terms-query {"termQuery":{"taxonomy":"genre","include":[31,32]}} --><!-- /wp:terms-query -->'
			. '<!-- wp:terms-query {"termQuery":{"include":[3]}} --><!-- /wp:terms-query -->';
		$maps    = array(
			'term.genre' => array(
				31 => 'sci-fi',
				32 => 'poetry',
			),
		) + self::MAPS;

		$portable = EntityReferences::to_portable( $content, $maps );

		$this->assertStringContainsString( '"include":["term.genre:sci-fi","term.genre:poetry"]', $portable );
		$this->assertStringContainsString( '"include":["category:日本語"]', $portable );
		$this->assertSame(
			$content,
			EntityReferences::to_wordpress(
				$portable,
				array(
					'term.genre:sci-fi' => 31,
					'term.genre:poetry' => 32,
					'category:日本語'      => 3,
				)
			)
		);
	}

	/**
	 * Flags menu links that do not say what they point at.
	 */
	public function test_reports_links_to_unnamed_items(): void {
		$content = '<!-- wp:navigation-link {"label":"Shop","id":9,"url":"/shop/","kind":"post-type"} /-->';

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
