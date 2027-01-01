<?php
/**
 * Tests reading and validating source directories, including diagnostics that must name the file.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

require_once __DIR__ . '/class-sourcefilestestcase.php';

use PHPUnit\Framework\Attributes\DataProvider;
use Staticberg\Source\SourceException;
use Staticberg\Source\SourceFilesystem;
use Staticberg\Source\SourceReader;

/**
 * Verifies the committed fixture is valid and each kind of broken source fails with a precise error.
 */
final class SourceReaderTest extends SourceFilesTestCase {
	/**
	 * Reads the committed golden fixture.
	 */
	public function test_reads_the_fixture(): void {
		$source = ( new SourceReader() )->read( $this->copy_fixture() );

		$this->assertCount( 11, $source->documents );
		$this->assertCount( 3, $source->categories );
		$this->assertCount( 2, $source->tags );
		$this->assertArrayHasKey( 'public/media/2026/10/photo.png', $source->media );
		$this->assertSame( 'Staticberg fixture', $source->settings['title'] );
	}

	/**
	 * Reads the fixture's design: templates, parts, patterns, a menu, global styles, and the logo and icon.
	 */
	public function test_reads_the_fixture_design(): void {
		$source = ( new SourceReader() )->read( $this->copy_fixture() );

		$this->assertSame( array( 'landing', 'single' ), array_keys( $source->design->templates ) );
		$this->assertSame( 'A page with a hero.', $source->design->templates['landing']['description'] );
		$this->assertSame( 'header', $source->design->parts['header']['area'] );
		$this->assertSame( '', $source->design->parts['sidebar']['area'] );
		$this->assertStringContainsString( '"ref":"navigation:main-menu"', $source->design->parts['header']['content'] );
		$this->assertStringEndsNotWith( "\n", $source->design->parts['header']['content'], 'The final newline belongs to the file, not the markup.' );
		$this->assertSame( array( 'byline', 'callout', 'hero' ), array_column( $source->design->patterns, 'slug' ) );
		$this->assertSame( array( 'main-menu' ), array_column( $source->design->menus, 'slug' ) );
		$this->assertSame( '#aa3300', $source->design->global_styles->settings->color->palette->custom[0]->color );
		$this->assertSame( 'public/media/2026/10/icon.png', $source->settings['icon'] );
	}

	/**
	 * Reads the fixture's fonts: installed families with local and external sources, and the files they name.
	 */
	public function test_reads_the_fixture_fonts(): void {
		$source = ( new SourceReader() )->read( $this->copy_fixture() );

		$this->assertSame( array( 'fixture-sans' ), array_column( $source->design->font_families, 'slug' ) );
		$this->assertSame( 'public/design/fonts/fixture-sans-400.woff2', $source->design->font_families[0]['faces'][0]['src'] );
		$this->assertSame( array( 'public/design/fonts/fixture-sans-700.woff2', 'https://fonts.example/fixture-sans-700.woff' ), $source->design->font_families[0]['faces'][1]['src'] );
		$this->assertSame( array( 'public/design/fonts/fixture-sans-400.woff2', 'public/design/fonts/fixture-sans-700.woff2' ), array_keys( $source->design->font_files ) );
		$this->assertSame( 'fixture-sans', $source->design->global_styles->settings->typography->fontFamilies->custom[0]->slug );
	}

	/**
	 * Names the file when a font refers to a file that is not in `public/design/fonts/`.
	 */
	public function test_rejects_dangling_font_references(): void {
		$this->copy_fixture();
		$fonts  = SourceFilesystem::read_file( $this->directory . '/.staticberg/fonts.json' );
		$styles = SourceFilesystem::read_file( $this->directory . '/.staticberg/global-styles.json' );

		$this->put( '.staticberg/fonts.json', str_replace( 'fixture-sans-700.woff2', 'gone.woff2', $fonts ) );
		$this->assert_failure( 'missing_reference', '.staticberg/fonts.json', 'gone.woff2' );
		$this->put( '.staticberg/fonts.json', $fonts );

		$this->put( '.staticberg/global-styles.json', str_replace( 'fixture-sans-400.woff2', 'gone.woff2', $styles ) );
		$this->assert_failure( 'missing_reference', '.staticberg/global-styles.json', 'gone.woff2' );
	}

	/**
	 * Ignores dotfiles that keep an empty fonts directory in Git, and files elsewhere under `public/design/`.
	 */
	public function test_font_files_ignore_placeholders(): void {
		$this->copy_fixture();
		$this->put( 'public/design/fonts/.gitkeep', '' );
		$this->put( 'public/design/other/readme.txt', 'x' );

		$source = ( new SourceReader() )->read( $this->directory );

		$this->assertCount( 2, $source->design->font_files );
	}

	/**
	 * Gives a template with no details file entry its slug as title.
	 */
	public function test_template_without_details_uses_its_slug(): void {
		$this->copy_fixture();
		$this->put( '.staticberg/parts/footer.html', '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->' );

		$source = ( new SourceReader() )->read( $this->directory );

		$this->assertSame( 'footer', $source->design->parts['footer']['title'] );
		$this->assertSame( '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->', $source->design->parts['footer']['content'] );
	}

	/**
	 * Rejects design files that are wrong in a way import cannot recover from, naming the file.
	 */
	public function test_rejects_broken_design(): void {
		$this->copy_fixture();
		$details = SourceFilesystem::read_file( $this->directory . '/.staticberg/templates.json' );

		$this->put( '.staticberg/templates.json', str_replace( '"sidebar"', '"missing"', $details ) );
		$this->assert_failure( 'missing_reference', '.staticberg/templates.json', 'missing' );
		$this->put( '.staticberg/templates.json', $details );

		$this->put( '.staticberg/parts/Upper.html', 'x' );
		$this->assert_failure( 'invalid_path', '.staticberg/parts/Upper.html' );
		SourceFilesystem::remove_tree( $this->directory . '/.staticberg/parts/Upper.html' );

		$this->put( '.staticberg/templates/nested/x.html', 'x' );
		$this->assert_failure( 'unsupported_file', '.staticberg/templates/nested/x.html' );
		SourceFilesystem::remove_tree( $this->directory . '/.staticberg/templates/nested' );

		$this->put( '.staticberg/templates/single.html', '<!-- wp:block {"ref":"pattern:nope"} /-->' );
		$this->assert_failure( 'missing_reference', '.staticberg/templates/single.html', 'pattern:nope' );

		$this->put( '.staticberg/templates/single.html', '<!-- wp:navigation {"ref":4} /-->' );
		$this->assert_failure( 'unsupported_feature', '.staticberg/templates/single.html', 'database ID 4' );

		$this->put( '.staticberg/templates/single.html', '<img src="public/media/2026/10/gone.png"/>' );
		$this->assert_failure( 'missing_reference', '.staticberg/templates/single.html', 'gone.png' );

		$this->put( '.staticberg/templates/single.html', '<!-- wp:latest-posts {"selectedAuthor":3} /-->' );
		$this->assert_failure( 'unsupported_feature', '.staticberg/templates/single.html', 'core/latest-posts' );

		// IDs nested in a Query Loop are references too: a raw one is rejected, and a portable one must exist.
		$this->put( '.staticberg/templates/single.html', '<!-- wp:query {"query":{"taxQuery":{"include":{"category":[3]}}}} --><!-- /wp:query -->' );
		$this->assert_failure( 'unsupported_feature', '.staticberg/templates/single.html', 'database ID 3' );
		$this->put( '.staticberg/templates/single.html', '<!-- wp:query {"query":{"taxQuery":{"include":{"category":["category:nope"]}}}} --><!-- /wp:query -->' );
		$this->assert_failure( 'missing_reference', '.staticberg/templates/single.html', 'category:nope' );
	}

	/**
	 * Names the file when menus, global styles, or the logo refer to something that does not exist.
	 */
	public function test_rejects_dangling_design_references(): void {
		$this->copy_fixture();
		$menu     = SourceFilesystem::read_file( $this->directory . '/.staticberg/navigation.json' );
		$styles   = SourceFilesystem::read_file( $this->directory . '/.staticberg/global-styles.json' );
		$settings = SourceFilesystem::read_file( $this->directory . '/.staticberg/site.json' );

		$this->put( '.staticberg/navigation.json', str_replace( 'page:about', 'page:nowhere', $menu ) );
		$this->assert_failure( 'missing_reference', '.staticberg/navigation.json', 'page:nowhere' );
		$this->put( '.staticberg/navigation.json', $menu );

		$this->put( '.staticberg/global-styles.json', str_replace( 'photo.png', 'gone.png', $styles ) );
		$this->assert_failure( 'missing_reference', '.staticberg/global-styles.json', 'gone.png' );
		$this->put( '.staticberg/global-styles.json', $styles );

		$this->put( '.staticberg/site.json', str_replace( '"icon": "public/media/2026/10/icon.png"', '"icon": "public/media/2026/10/gone.png"', $settings ) );
		$this->assert_failure( 'missing_reference', '.staticberg/site.json', 'gone.png' );
		$this->put( '.staticberg/site.json', str_replace( '"icon": "public/media/2026/10/icon.png"', '"icon": "elsewhere/icon.png"', $settings ) );
		$this->assert_failure( 'invalid_file', '.staticberg/site.json', 'public/media/' );
	}

	/**
	 * Refuses references to pages, posts, and terms that source does not define.
	 */
	public function test_rejects_dangling_content_references(): void {
		$this->copy_fixture();

		$markup = array(
			'post:nope'       => '<!-- wp:navigation-link {"id":"post:nope","type":"post","kind":"post-type"} /-->',
			'category:nope'   => '<!-- wp:navigation-link {"id":"category:nope","type":"category","kind":"taxonomy"} /-->',
			'tag:nope'        => '<!-- wp:navigation-link {"id":"tag:nope","type":"tag","kind":"taxonomy"} /-->',
			'navigation:nope' => '<!-- wp:navigation {"ref":"navigation:nope"} /-->',
			'pattern:nope'    => '<!-- wp:block {"ref":"pattern:nope"} /-->',
			'page:nope'       => '<!-- wp:page-list {"parentPageID":"page:nope"} /-->',
		);
		foreach ( $markup as $reference => $block ) {
			$this->put( 'content/posts/extra.html', "---\ntitle: Extra\ndate: '2026-01-01T00:00:00Z'\n---\n" . $block . "\n" );
			$this->assert_failure( 'missing_reference', 'content/posts/extra.html', $reference );
		}
	}

	/**
	 * Rejects a directory that is not a source.
	 */
	public function test_requires_site_settings(): void {
		$this->put( 'content/posts/a.html', 'x' );

		$this->assert_failure( 'invalid_file', '.staticberg/site.json' );
	}

	/**
	 * Reads the address the fixture records, both with the rest of the source and on its own.
	 */
	public function test_reads_the_recorded_destination(): void {
		$directory = $this->copy_fixture();

		$this->assertSame( 'https://example.org/project/', ( new SourceReader() )->read( $directory )->destination );
		$this->assertSame( 'https://example.org/project/', ( new SourceReader() )->read_destination( $directory ) );
		$this->assertSame( 'https://example.org/project/', ( new SourceReader() )->resolve_destination( $directory ) );
	}

	/**
	 * An address given directly wins over the recorded one, and needs no readable source.
	 */
	public function test_an_address_given_overrides_the_recorded_one(): void {
		$directory = $this->copy_fixture();

		$this->assertSame( 'https://preview.example/', ( new SourceReader() )->resolve_destination( $directory, ' https://preview.example/ ' ) );
		$this->assertSame( 'https://preview.example/', ( new SourceReader() )->resolve_destination( $this->directory . '/missing', 'https://preview.example/' ) );
	}

	/**
	 * A source that records no address is refused unless one is given, and says how to fix it.
	 */
	public function test_requires_an_address_from_somewhere(): void {
		$directory = $this->copy_fixture();
		$file      = $directory . '/.staticberg/site.json';
		SourceFilesystem::write_file( $file, str_replace( ",\n    \"destination\": \"https://example.org/project/\"", '', SourceFilesystem::read_file( $file ) ) );

		$this->assertSame( '', ( new SourceReader() )->read_destination( $directory ) );
		$this->assertSame( 'https://given.example/', ( new SourceReader() )->resolve_destination( $directory, 'https://given.example/' ) );
		try {
			( new SourceReader() )->resolve_destination( $directory );
			$this->fail( 'Expected a source without an address to be refused.' );
		} catch ( SourceException $exception ) {
			$this->assertSame( 'destination_required', $exception->get_error_code() );
			$this->assertSame( '.staticberg/site.json', $exception->get_source_path() );
			$this->assertStringContainsString( '--destination', $exception->getMessage() );
		}
	}

	/**
	 * An address given directly follows the rule a recorded one does, so a flag or input cannot smuggle in what site.json refuses.
	 *
	 * @param string $address Address given directly.
	 */
	#[DataProvider( 'unusable_overrides' )]
	public function test_an_unusable_address_given_is_refused( string $address ): void {
		$directory = $this->copy_fixture();

		try {
			( new SourceReader() )->resolve_destination( $directory, $address );
			$this->fail( 'Expected the address to be refused.' );
		} catch ( SourceException $exception ) {
			$this->assertSame( 'invalid_destination', $exception->get_error_code() );
		}
	}

	/**
	 * Addresses a build must not be given.
	 *
	 * @return array<string, array{string}> Address by description.
	 */
	public static function unusable_overrides(): array {
		return array(
			'a query'      => array( 'https://example.org/blog/?x=1' ),
			'a fragment'   => array( 'https://example.org/blog/#top' ),
			'credentials'  => array( 'https://user:pass@example.org/' ),
			'a space'      => array( 'https://example.org/my blog/' ),
			'a newline'    => array( "https://example.org/\nurl=https://evil.example/" ),
			'another type' => array( 'ftp://example.org/' ),
			'no scheme'    => array( 'example.org/blog/' ),
		);
	}

	/**
	 * A directory that is not a source cannot say where it is published.
	 */
	public function test_a_directory_without_settings_has_no_address(): void {
		$this->put( 'content/posts/a.html', 'x' );

		$this->expectException( SourceException::class );
		( new SourceReader() )->read_destination( $this->directory );
	}

	/**
	 * Rejects configuration files that this version does not define instead of ignoring them.
	 */
	public function test_rejects_unknown_configuration_files(): void {
		$this->copy_fixture();
		$this->put( '.staticberg/menus.json', '{}' );

		$this->assert_failure( 'unsupported_file', '.staticberg/menus.json' );
	}

	/**
	 * Reads custom post type items and custom taxonomy terms, and lets markup name both.
	 */
	public function test_reads_custom_post_types(): void {
		$this->copy_fixture();
		$this->put_custom_type_source( 'genre: [sci-fi]', 'type.book:series/one' );

		$source = ( new SourceReader() )->read( $this->directory );
		$items  = array_values( array_filter( $source->documents, static fn( $document ): bool => 'book' === $document->type ) );

		$this->assertSame( array( 'series', 'series/one' ), array_column( $items, 'path' ) );
		$this->assertSame( array( 'genre' => array( 'sci-fi' ) ), $items[1]->terms );
		$this->assertSame( array( 'sci-fi' ), array_column( $source->taxonomies['genre'], 'slug' ) );
	}

	/**
	 * Names the file with a term or reference that nothing in the source defines.
	 */
	public function test_rejects_undefined_custom_terms_and_items(): void {
		$this->copy_fixture();
		$this->put_custom_type_source( 'genre: [horror]', 'type.book:series/one' );
		$this->assert_failure( 'missing_reference', 'content/types/book/series/one.html', 'horror' );

		$this->put_custom_type_source( 'genre: [sci-fi]', 'type.book:gone' );
		$this->assert_failure( 'missing_reference', 'content/types/book/series/one.html', 'type.book:gone' );
	}

	/**
	 * Refuses folders under content/types that cannot hold a custom type's items.
	 */
	public function test_rejects_reserved_type_folders(): void {
		$this->copy_fixture();
		$this->put( 'content/types/page/a.html', "---\ntitle: A\ndate: '2026-01-01T00:00:00Z'\n---\n\nx\n" );

		$this->assert_failure( 'unsupported_file', 'content/types/page/a.html' );
	}

	/**
	 * Adds a hierarchical custom type with a taxonomy to the copied fixture.
	 *
	 * @param string $terms     Terms of the child item, as inline YAML.
	 * @param string $reference Item that the child's Query Loop excludes.
	 */
	private function put_custom_type_source( string $terms, string $reference ): void {
		$file               = $this->directory . '/.staticberg/taxonomies.json';
		$data               = json_decode( SourceFilesystem::read_file( $file ), true );
		$data['taxonomies'] = array(
			'genre' => array(
				array(
					'slug' => 'sci-fi',
					'name' => 'Sci-fi',
				),
			),
		);
		$this->put( '.staticberg/taxonomies.json', (string) json_encode( $data ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Unit tests run without WordPress.
		$this->put( 'content/types/book/series.html', "---\ntitle: Series\ndate: '2026-01-01T00:00:00Z'\n---\n\nx\n" );
		$this->put( 'content/types/book/series/one.html', "---\ntitle: One\ndate: '2026-01-01T00:00:00Z'\nterms: { " . $terms . " }\n---\n\n<!-- wp:query {\"query\":{\"postType\":\"book\",\"exclude\":[\"" . $reference . "\"]}} --><!-- /wp:query -->\n" );
	}

	/**
	 * Names the content file that uses an undefined category.
	 */
	public function test_rejects_undefined_category(): void {
		$this->copy_fixture();
		$this->put( 'content/posts/extra.html', "---\ntitle: Extra\ndate: '2026-01-01T00:00:00Z'\ncategories: [nope]\n---\n<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->\n" );

		$this->assert_failure( 'missing_reference', 'content/posts/extra.html', 'nope' );
	}

	/**
	 * Names the child page whose parent page file is absent.
	 */
	public function test_rejects_missing_parent_page(): void {
		$this->copy_fixture();
		SourceFilesystem::remove_tree( $this->directory . '/content/pages/docs.html' );

		$this->assert_failure( 'missing_reference', 'content/pages/docs/install.html', 'docs' );
	}

	/**
	 * Refuses a documentation page as the posts page, which WordPress could not list posts on.
	 */
	public function test_rejects_a_documentation_posts_page(): void {
		$this->copy_fixture();
		$file     = $this->directory . '/.staticberg/site.json';
		$settings = json_decode( SourceFilesystem::read_file( $file ), true );

		$settings['site']['homepage']['postsPage'] = 'guide';
		$settings['docs']                          = array(
			'sections' => array(
				array(
					'title'     => 'Guide',
					'directory' => 'guide',
				),
			),
		);
		$this->put( '.staticberg/site.json', (string) json_encode( $settings ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Unit tests run without WordPress.
		$this->put( 'guide/index.md', "---\ntitle: Guide\n---\nStart.\n" );

		$this->assert_failure( 'unsupported_feature', '.staticberg/site.json', 'posts page' );
	}

	/**
	 * Names the content file that references an upload that is not there.
	 */
	public function test_rejects_missing_media(): void {
		$this->copy_fixture();
		SourceFilesystem::remove_tree( $this->directory . '/public/media/2026/10/photo.png' );
		SourceFilesystem::remove_tree( $this->directory . '/.staticberg/media.json' );

		$this->assert_failure( 'missing_reference', 'content/pages/home.html', 'photo.png' );
	}

	/**
	 * Rejects two files that would collide on a case-insensitive filesystem.
	 */
	public function test_rejects_case_colliding_slugs(): void {
		$this->copy_fixture();
		$this->put( 'content/posts/Older.html', "---\ntitle: Dup\ndate: '2026-01-01T00:00:00Z'\n---\n<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->\n" );

		$this->assert_failure( 'path_collision', 'content/posts/' );
	}

	/**
	 * Explains blocks that point at site entities source cannot carry yet.
	 */
	public function test_rejects_unsupported_block_references(): void {
		$this->copy_fixture();
		$this->put( 'content/posts/reusable.html', "---\ntitle: Reusable\ndate: '2026-01-01T00:00:00Z'\n---\n<!-- wp:block {\"ref\":5} /-->\n" );

		$this->assert_failure( 'unsupported_feature', 'content/posts/reusable.html' );
	}

	/**
	 * Rejects a source that does not say which theme it was written with.
	 */
	public function test_requires_a_theme(): void {
		$this->copy_fixture();
		$this->put( '.staticberg/site.json', '{"formatVersion":1,"site":{}}' );

		$this->assert_failure( 'theme_required', '.staticberg/site.json' );
	}

	/**
	 * Reads a local theme's files and ignores other directories under themes/.
	 */
	public function test_reads_a_local_theme(): void {
		$this->declare_local_theme();
		$this->put( 'themes/mine/style.css', '/* Theme Name: Mine */' );
		$this->put( 'themes/mine/templates/index.html', 'x' );
		$this->put( 'themes/mine/.env', 'SECRET=1' );
		$this->put( 'themes/other/notes.txt', 'x' );

		$source = ( new SourceReader() )->read( $this->directory );

		$this->assertSame( array( 'style.css', 'templates/index.html' ), array_keys( $source->theme_files ) );
	}

	/**
	 * Names the missing directory of a declared local theme.
	 */
	public function test_rejects_missing_local_theme(): void {
		$this->declare_local_theme();

		$this->assert_failure( 'missing_reference', 'themes/mine' );
	}

	/**
	 * Copies the fixture and declares a local theme in it.
	 */
	private function declare_local_theme(): void {
		$this->copy_fixture();
		// The fixture's design refers to its pages, so a local-theme test drops all of it and keeps only the declaration.
		SourceFilesystem::remove_tree( $this->directory . '/.staticberg' );
		SourceFilesystem::remove_tree( $this->directory . '/content' );
		$this->put( '.staticberg/site.json', '{"formatVersion":1,"theme":{"source":"local","slug":"mine"}}' );
	}

	/**
	 * Copies the committed fixture into the test directory.
	 *
	 * @return string The directory holding the copy.
	 */
	private function copy_fixture(): string {
		$fixture = dirname( __DIR__, 2 ) . '/fixtures/source';
		foreach ( SourceFilesystem::list_files( $fixture ) as $relative => $absolute ) {
			SourceFilesystem::copy_file( $absolute, $this->directory . '/' . $relative );
		}

		return $this->directory;
	}

	/**
	 * Asserts reading fails with a code, naming the affected file and optionally mentioning a detail.
	 *
	 * @param string $code          Expected error code.
	 * @param string $path_fragment Text the exception's source path must contain.
	 * @param string $detail        Text the message must contain, if any.
	 */
	private function assert_failure( string $code, string $path_fragment, string $detail = '' ): void {
		try {
			( new SourceReader() )->read( $this->directory );
			$this->fail( 'Expected the source to be rejected.' );
		} catch ( SourceException $exception ) {
			$this->assertSame( $code, $exception->get_error_code() );
			$this->assertStringContainsString( $path_fragment, $exception->get_source_path() . ' ' . $exception->getMessage() );
			$this->assertStringContainsString( $detail, $exception->getMessage() );
		}
	}
}
