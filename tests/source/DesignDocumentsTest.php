<?php
/**
 * Tests the design source files: templates, patterns, navigation, and global styles.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Staticberg\Source\FontsDocument;
use Staticberg\Source\GlobalStylesDocument;
use Staticberg\Source\GlobalStylesMedia;
use Staticberg\Source\NavigationDocument;
use Staticberg\Source\PatternsDocument;
use Staticberg\Source\SourceException;
use Staticberg\Source\TemplatesDocument;

/**
 * Verifies each document round-trips, serializes deterministically, and rejects malformed input by file.
 */
final class DesignDocumentsTest extends TestCase {
	/**
	 * Round-trips template details, sorted by slug, omitting empty values.
	 */
	public function test_templates_round_trip(): void {
		$json = '{"formatVersion":1,"templates":[{"slug":"single","title":"Single","suggestion":true},{"slug":"landing","title":"Landing","description":"A hero."}],"parts":[{"slug":"header","title":"Header","area":"header"}]}';

		$parsed     = TemplatesDocument::parse( $json );
		$serialized = TemplatesDocument::serialize( $parsed['templates'], $parsed['parts'] );

		$this->assertEquals( $parsed, TemplatesDocument::parse( $serialized ) );
		$this->assertLessThan( strpos( $serialized, '"single"' ), strpos( $serialized, '"landing"' ) );
		$this->assertStringNotContainsString( '"description": ""', $serialized );
		$this->assertTrue( $parsed['templates']['single']['suggestion'] );
		$this->assertSame( '', TemplatesDocument::serialize( array(), array() ) );
	}

	/**
	 * Names the file for template and part markup.
	 */
	public function test_template_file_paths(): void {
		$this->assertSame( '.staticberg/templates/single.html', TemplatesDocument::file_path( TemplatesDocument::TEMPLATE, 'single' ) );
		$this->assertSame( '.staticberg/parts/header.html', TemplatesDocument::file_path( TemplatesDocument::PART, 'header' ) );
		$this->assertTrue( TemplatesDocument::is_file_slug( 'wp-custom-template_x1' ) );
		$this->assertFalse( TemplatesDocument::is_file_slug( 'Upper' ) );
		$this->assertFalse( TemplatesDocument::is_file_slug( '../x' ) );
		$this->assertFalse( TemplatesDocument::is_file_slug( '-x' ) );
	}

	/**
	 * Round-trips fonts, sorting families by slug and faces by style and weight, and keeping a list of sources a list.
	 */
	public function test_fonts_round_trip(): void {
		$json = '{"formatVersion":1,"families":[{"slug":"lora","name":"Lora","fontFamily":"Lora, serif","faces":[{"src":"public/design/fonts/l.ttf","fontFamily":"Lora","fontWeight":700,"fontStyle":"normal"}]},{"slug":"inter","name":"Inter","fontFamily":"Inter","preview":"https://s.w.org/i.svg","faces":[{"fontFamily":"Inter","fontWeight":"700","src":["public/design/fonts/b.woff2","https://x.example/b.woff"]},{"fontFamily":"Inter","fontWeight":"400","src":"public/design/fonts/a.woff2"}]}]}';

		$parsed     = FontsDocument::parse( $json );
		$serialized = FontsDocument::serialize( $parsed );

		// Serializing sorts, so what was read in file order must come back sorted and then stay put.
		$this->assertSame( $serialized, FontsDocument::serialize( FontsDocument::parse( $serialized ) ) );
		$this->assertSame( 'lora', $parsed[0]['slug'] );
		$this->assertSame( 'inter', json_decode( $serialized, true )['families'][0]['slug'] );
		$this->assertSame( array( '400', '700' ), array_column( json_decode( $serialized, true )['families'][0]['faces'], 'fontWeight' ) );
		$this->assertSame( 700, json_decode( $serialized, true )['families'][1]['faces'][0]['fontWeight'] );
		$this->assertSame( '', FontsDocument::serialize( array() ) );
	}

	/**
	 * Round-trips patterns and categories, defaulting to synced and sorting by slug.
	 */
	public function test_patterns_round_trip(): void {
		$json = '{"formatVersion":1,"categories":[{"slug":"banners","name":"Banners"}],"patterns":[{"slug":"b","title":"B","sync":"unsynced","content":"<!-- wp:paragraph {\"a\":\"\\\\\"} /-->"},{"slug":"a","title":"A","categories":["banners"],"content":""}]}';

		$parsed     = PatternsDocument::parse( $json );
		$serialized = PatternsDocument::serialize( $parsed['categories'], $parsed['patterns'] );

		$this->assertSame( 'synced', $parsed['patterns'][1]['sync'] );
		$this->assertSame(
			PatternsDocument::parse( $serialized ),
			array(
				'categories' => $parsed['categories'],
				'patterns'   => array( $parsed['patterns'][1], $parsed['patterns'][0] ),
			)
		);
		$this->assertSame( '<!-- wp:paragraph {"a":"\\"} /-->', $parsed['patterns'][0]['content'] );
		$this->assertSame( '', PatternsDocument::serialize( array(), array() ) );
	}

	/**
	 * Round-trips menus.
	 */
	public function test_navigation_round_trip(): void {
		$menus = NavigationDocument::parse( '{"formatVersion":1,"menus":[{"slug":"main","title":"Main","content":"<!-- wp:page-list /-->"}]}' );

		$this->assertSame( $menus, NavigationDocument::parse( NavigationDocument::serialize( $menus ) ) );
		$this->assertSame( '', NavigationDocument::serialize( array() ) );
	}

	/**
	 * Rejects files that cannot be imported safely, naming the file.
	 *
	 * @param string $kind Document class short name.
	 * @param string $json File contents.
	 * @param string $code Expected error code.
	 */
	#[DataProvider( 'bad_files' )]
	public function test_rejects_bad_files( string $kind, string $json, string $code ): void {
		$class = 'Staticberg\\Source\\' . $kind;
		try {
			$class::parse( $json );
			$this->fail( 'Expected a SourceException.' );
		} catch ( SourceException $exception ) {
			$this->assertSame( $code, $exception->get_error_code() );
			$this->assertStringStartsWith( '.staticberg/', $exception->get_source_path() );
		}
	}

	/**
	 * Provides invalid design files.
	 *
	 * @return array<string, array{string, string, string}> Document, contents, and expected code.
	 */
	public static function bad_files(): array {
		return array(
			'unknown template key'      => array( 'TemplatesDocument', '{"formatVersion":1,"templates":[{"slug":"a","colour":"red"}]}', 'invalid_file' ),
			'uppercase template slug'   => array( 'TemplatesDocument', '{"formatVersion":1,"templates":[{"slug":"A"}]}', 'invalid_file' ),
			'duplicate part slug'       => array( 'TemplatesDocument', '{"formatVersion":1,"parts":[{"slug":"a"},{"slug":"a"}]}', 'invalid_file' ),
			'bad part area'             => array( 'TemplatesDocument', '{"formatVersion":1,"parts":[{"slug":"a","area":"Header Area"}]}', 'invalid_file' ),
			'suggestion not a boolean'  => array( 'TemplatesDocument', '{"formatVersion":1,"templates":[{"slug":"a","suggestion":"yes"}]}', 'invalid_file' ),
			'templates not a list'      => array( 'TemplatesDocument', '{"formatVersion":1,"templates":{"a":{}}}', 'invalid_file' ),
			'bad sync status'           => array( 'PatternsDocument', '{"formatVersion":1,"patterns":[{"slug":"a","title":"A","sync":"partial"}]}', 'invalid_file' ),
			'undefined category'        => array( 'PatternsDocument', '{"formatVersion":1,"patterns":[{"slug":"a","title":"A","categories":["x"]}]}', 'missing_reference' ),
			'pattern without title'     => array( 'PatternsDocument', '{"formatVersion":1,"patterns":[{"slug":"a"}]}', 'invalid_file' ),
			'slug with a slash'         => array( 'PatternsDocument', '{"formatVersion":1,"patterns":[{"slug":"a/b","title":"A"}]}', 'invalid_file' ),
			'duplicate pattern'         => array( 'PatternsDocument', '{"formatVersion":1,"patterns":[{"slug":"a","title":"A"},{"slug":"a","title":"B"}]}', 'invalid_file' ),
			'menu content not a string' => array( 'NavigationDocument', '{"formatVersion":1,"menus":[{"slug":"a","content":5}]}', 'invalid_file' ),
			'unsupported version'       => array( 'NavigationDocument', '{"formatVersion":2,"menus":[]}', 'invalid_file' ),
			'font unknown setting'      => array( 'FontsDocument', '{"formatVersion":1,"families":[{"slug":"a","name":"A","fontFamily":"A","faces":[{"fontFamily":"A","src":"https://x.example/a.woff2","colour":"red"}]}]}', 'invalid_file' ),
			'font without a source'     => array( 'FontsDocument', '{"formatVersion":1,"families":[{"slug":"a","name":"A","fontFamily":"A","faces":[{"fontFamily":"A"}]}]}', 'invalid_file' ),
			'font source elsewhere'     => array( 'FontsDocument', '{"formatVersion":1,"families":[{"slug":"a","name":"A","fontFamily":"A","faces":[{"fontFamily":"A","src":"public/media/a.woff2"}]}]}', 'invalid_file' ),
			'font source not a url'     => array( 'FontsDocument', '{"formatVersion":1,"families":[{"slug":"a","name":"A","fontFamily":"A","faces":[{"fontFamily":"A","src":"data:font/woff2;base64,AA=="}]}]}', 'invalid_file' ),
			'font source traversal'     => array( 'FontsDocument', '{"formatVersion":1,"families":[{"slug":"a","name":"A","fontFamily":"A","faces":[{"fontFamily":"A","src":"public/design/fonts/../../x.woff2"}]}]}', 'invalid_path' ),
			'font source empty list'    => array( 'FontsDocument', '{"formatVersion":1,"families":[{"slug":"a","name":"A","fontFamily":"A","faces":[{"fontFamily":"A","src":[]}]}]}', 'invalid_file' ),
			'font setting not a string' => array( 'FontsDocument', '{"formatVersion":1,"families":[{"slug":"a","name":"A","fontFamily":"A","faces":[{"fontFamily":"A","src":"https://x.example/a.woff2","fontStyle":3}]}]}', 'invalid_file' ),
			'duplicate font family'     => array( 'FontsDocument', '{"formatVersion":1,"families":[{"slug":"a","name":"A","fontFamily":"A"},{"slug":"a","name":"B","fontFamily":"B"}]}', 'invalid_file' ),
			'font without a name'       => array( 'FontsDocument', '{"formatVersion":1,"families":[{"slug":"a","fontFamily":"A"}]}', 'invalid_file' ),
			'styles are a list'         => array( 'GlobalStylesDocument', '[]', 'invalid_file' ),
			'styles unknown key'        => array( 'GlobalStylesDocument', '{"version":3,"templateParts":[]}', 'invalid_file' ),
			'styles version type'       => array( 'GlobalStylesDocument', '{"version":"3"}', 'invalid_file' ),
			'styles not json'           => array( 'GlobalStylesDocument', '{', 'invalid_file' ),
			'styles settings not map'   => array( 'GlobalStylesDocument', '{"settings":[1]}', 'invalid_file' ),
		);
	}

	/**
	 * Sorts keys at every depth, keeps list order, and keeps an empty object an object.
	 */
	public function test_global_styles_are_sorted_and_normalized(): void {
		$styles = GlobalStylesDocument::parse( '{"$schema":"x","styles":{"z":1,"a":{"list":[3,1,2],"empty":{}}},"version":3}' );

		$text = GlobalStylesDocument::serialize( $styles );

		$this->assertStringNotContainsString( '$schema', $text );
		$this->assertLessThan( strpos( $text, '"z"' ), strpos( $text, '"a"' ) );
		$this->assertStringContainsString( '"empty": {}', $text );
		$this->assertSame( array( 3, 1, 2 ), json_decode( $text, true )['styles']['a']['list'] );
		$this->assertSame( $text, GlobalStylesDocument::serialize( GlobalStylesDocument::parse( $text ) ) );
	}

	/**
	 * Lists the hosts of active fonts' external files, per family, for every origin and per-block fonts.
	 */
	public function test_global_styles_external_fonts(): void {
		$styles = GlobalStylesDocument::parse(
			'{"settings":{"typography":{"fontFamilies":{"custom":['
			. '{"name":"Inter","slug":"inter","fontFace":[{"src":["public/design/fonts/inter.woff2","HTTPS://CDN.example:8443/inter.woff","https://b.example/x"]},{"src":"https://cdn.example/bold.woff"}]},'
			. '{"name":"Local","fontFace":[{"src":"public/design/fonts/local.woff2"}]},'
			. '{"slug":"no-faces","fontFamily":"Arial"}'
			. '],"theme":[{"slug":"theme-font","fontFace":[{"src":["file:./assets/a.woff2"]},{"src":["http://theme.example/a.woff2"]}]}]}},'
			. '"blocks":{"core/heading":{"typography":{"fontFamilies":{"custom":[{"name":"Heading","fontFace":[{"src":"https://h.example/h.woff2"}]}]}}}}}}'
		);

		$this->assertSame(
			array(
				'Heading'    => array( 'h.example' ),
				'Inter'      => array( 'b.example', 'cdn.example' ),
				'theme-font' => array( 'theme.example' ),
			),
			GlobalStylesDocument::external_fonts( $styles )
		);
		$this->assertSame( array(), GlobalStylesDocument::external_fonts( GlobalStylesDocument::parse( '{"styles":{}}' ) ) );
	}

	/**
	 * Converts WordPress's stored record to source form and back.
	 */
	public function test_global_styles_record_conversion(): void {
		$record = '{"version": 3, "isGlobalStylesUserThemeJSON": true, "styles": {"color": {"text": "#fff"}}}';

		$styles = GlobalStylesDocument::from_record( $record );

		$this->assertNotNull( $styles );
		$this->assertObjectNotHasProperty( 'isGlobalStylesUserThemeJSON', $styles );
		$back = GlobalStylesDocument::to_record( $styles, 3 );
		$this->assertTrue( get_object_vars( $back )['isGlobalStylesUserThemeJSON'] );
		$this->assertSame( '#fff', $back->styles->color->text );
		$this->assertSame( 2, GlobalStylesDocument::to_record( new \stdClass(), 2 )->version );
	}

	/**
	 * Accepts the empty list WordPress stores for a part the user has not changed, as after a Site Editor save.
	 */
	public function test_global_styles_record_with_empty_lists(): void {
		$record = '{"version":3,"isGlobalStylesUserThemeJSON":true,"settings":[],"styles":{"color":{"background":"#ffeedd"}}}';

		$styles = GlobalStylesDocument::from_record( $record );

		$this->assertNotNull( $styles );
		$this->assertObjectNotHasProperty( 'settings', $styles );
		$this->assertSame( '#ffeedd', GlobalStylesDocument::parse( GlobalStylesDocument::serialize( $styles ) )->styles->color->background );
		$this->assertNull( GlobalStylesDocument::from_record( '{"version":3,"isGlobalStylesUserThemeJSON":true,"settings":[],"styles":[]}' ) );
	}

	/**
	 * Treats a record WordPress created by itself, or one that is not JSON, as having nothing to export.
	 */
	public function test_global_styles_record_without_customization_is_null(): void {
		$this->assertNull( GlobalStylesDocument::from_record( '{"version": 3, "isGlobalStylesUserThemeJSON": true }' ) );
		$this->assertNull( GlobalStylesDocument::from_record( 'not json' ) );
		$this->assertNull( GlobalStylesDocument::from_record( '[]' ) );
	}

	/**
	 * Finds and rewrites attachment IDs that sit next to a URL, wherever they are nested.
	 */
	public function test_global_styles_media_ids(): void {
		$styles  = json_decode( '{"styles":{"background":{"backgroundImage":{"id":12,"url":"https://a.test/uploads/x.png"}},"blocks":[{"id":5,"label":"no url"},{"id":7,"url":"https://other.test/y.png"}]}}' );
		$uploads = 'https://a.test/uploads';

		$this->assertSame( array( 12 ), GlobalStylesMedia::find_ids( $styles, $uploads ) );

		$remapped = GlobalStylesMedia::remap( $styles, static fn( int|string $id ): int|string => is_int( $id ) ? 'public/media/' . $id : $id );

		$this->assertSame( 'public/media/12', $remapped->styles->background->backgroundImage->id );
		$this->assertSame( 5, $remapped->styles->blocks[0]->id );
		$this->assertSame( 12, $styles->styles->background->backgroundImage->id, 'The original is not changed.' );
	}
}
