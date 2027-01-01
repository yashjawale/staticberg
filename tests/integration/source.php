<?php
/**
 * Runs the source export/import round trip inside the disposable wp-env site.
 *
 * Run on a freshly installed site with `npm run test:source`, which enables pretty permalinks and runs as an administrator.
 * The script deletes all posts, pages, attachments, categories, and tags it finds.
 *
 * @package Staticberg\Tests
 */

use Staticberg\Build\BuildStore;
use Staticberg\Source\SiteSettingsDocument;
use Staticberg\Source\SourceException;
use Staticberg\Source\SourceExporter;
use Staticberg\Source\SourceFilesystem;
use Staticberg\Source\SourceImporter;

require_once __DIR__ . '/helpers.php';

/**
 * Uploads a generated JPEG the way the media library does, so WordPress scales or rotates it as it would a photo.
 *
 * @param string $name        File name.
 * @param int    $width       Stored width in pixels.
 * @param int    $height      Stored height in pixels.
 * @param int    $orientation EXIF orientation; 6 means a camera held sideways.
 * @return int Attachment ID.
 * @throws RuntimeException When WordPress rejects the upload.
 */
function staticberg_source_test_photo( string $name, int $width, int $height, int $orientation = 1 ): int {
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	$file = wp_tempnam( $name );
	imagejpeg( imagecreatetruecolor( $width, $height ), $file );
	if ( 1 !== $orientation ) {
		// A minimal EXIF block holding only the Orientation tag, inserted right after the JPEG start marker.
		$exif = "Exif\0\0MM\0*\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01" . pack( 'n', $orientation ) . "\0\0\0\0\0\0";
		$jpeg = SourceFilesystem::read_file( $file );
		SourceFilesystem::write_file( $file, substr( $jpeg, 0, 2 ) . "\xFF\xE1" . pack( 'n', strlen( $exif ) + 2 ) . $exif . substr( $jpeg, 2 ) );
	}
	$attachment_id = media_handle_sideload(
		array(
			'name'     => $name,
			'tmp_name' => $file,
		),
		0
	);
	if ( is_wp_error( $attachment_id ) ) {
		throw new RuntimeException( esc_html( $attachment_id->get_error_message() ) );
	}

	return $attachment_id;
}

/**
 * Registers a custom post type and taxonomy for this process and, as a must-use plugin, for the requests that render
 * pages.
 *
 * @return string Path of the plugin file, which the caller deletes.
 */
function staticberg_source_test_register_types(): string {
	$plugin = WPMU_PLUGIN_DIR . '/staticberg-source-e2e.php';
	$code   = <<<'PHP'
<?php
/**
 * Types of the source round-trip test.
 */
function staticberg_source_test_types(): void {
	register_taxonomy( 'staticberg_genre', array( 'post', 'staticberg_book' ), array( 'public' => true, 'hierarchical' => true ) );
	register_post_type(
		'staticberg_book',
		array(
			'public'       => true,
			'has_archive'  => true,
			'hierarchical' => true,
			'taxonomies'   => array( 'category' ),
			'supports'     => array( 'title', 'editor', 'excerpt', 'thumbnail', 'page-attributes' ),
		)
	);
	foreach (
		array(
			'staticberg_author'   => array( 'string', true ),
			'staticberg_price'    => array( 'number', true ),
			'staticberg_in_print' => array( 'boolean', true ),
			'staticberg_related'  => array( 'integer', true ),
			'staticberg_links'    => array( 'string', false ),
		) as $key => list( $type, $single )
	) {
		register_post_meta( 'staticberg_book', $key, array( 'type' => $type, 'single' => $single, 'show_in_rest' => true ) );
	}
}
add_action( 'init', 'staticberg_source_test_types' );
PHP;
	wp_mkdir_p( WPMU_PLUGIN_DIR );
	SourceFilesystem::write_file( $plugin, $code . "\n" );
	require_once $plugin;
	// `init` has already run here.
	staticberg_source_test_types();
	flush_rewrite_rules( false );

	return $plugin;
}

/**
 * Adds custom post type items and custom taxonomy terms to site A, with each kind of reference to them.
 *
 * @param int $attachment_id Attachment ID of the shared test image.
 */
function staticberg_source_test_seed_types( int $attachment_id ): void {
	$fiction = wp_insert_term(
		'Science "fiction"',
		'staticberg_genre',
		array(
			'slug'        => 'sci-fi',
			'description' => 'Far & away',
		)
	)['term_id'];
	$space   = wp_insert_term(
		'Space',
		'staticberg_genre',
		array(
			'slug'   => 'space',
			'parent' => $fiction,
		)
	)['term_id'];
	// Distinct dates, so the archive lists them in the same order on both sites.
	$book  = static fn( string $slug, int $day, int $parent_id = 0 ): int => staticberg_source_test_insert(
		array(
			'post_type'    => 'staticberg_book',
			'post_title'   => 'Book "' . $slug . '"',
			'post_name'    => $slug,
			'post_parent'  => $parent_id,
			'post_date'    => '2026-01-0' . $day . ' 10:00:00',
			'post_excerpt' => 'About ' . $slug . '.',
			'post_content' => '<!-- wp:paragraph --><p><a href="' . home_url( '/docs/' ) . '">Docs</a></p><!-- /wp:paragraph -->',
		)
	);
	$alpha = $book( 'alpha', 2 );
	$saga  = $book( 'series', 3 );
	// Types without a title field, and untitled posts, leave it empty.
	wp_update_post(
		array(
			'ID'         => $book( 'untitled', 5 ),
			'post_title' => '',
		)
	);
	// Children come after every top-level item, as import creates them, so both sites list routes in the same ID order.
	$one = $book( 'one', 4, $saga );
	set_post_thumbnail( $alpha, $attachment_id );
	wp_set_object_terms( $alpha, array( 'news' ), 'category' );
	wp_set_object_terms( $alpha, array( $fiction ), 'staticberg_genre' );
	wp_set_object_terms( $one, array( $space ), 'staticberg_genre' );
	wp_set_object_terms( get_page_by_path( 'hello-source', OBJECT, 'post' )->ID, array( $fiction ), 'staticberg_genre' );
	// An unregistered custom field is not carried, which export must say; a hidden one is bookkeeping.
	add_post_meta( $one, 'isbn', '123' );
	add_post_meta( $alpha, '_hidden', '1' );
	// Registered ones are carried, with their types, and with their media and links made portable.
	add_post_meta( $alpha, 'staticberg_author', wp_slash( 'Ursula "U" \\ Vale' ) );
	add_post_meta( $alpha, 'staticberg_price', '12.5' );
	add_post_meta( $alpha, 'staticberg_in_print', true );
	add_post_meta( $alpha, 'staticberg_related', $one );
	add_post_meta( $alpha, 'staticberg_links', home_url( '/docs/' ) );
	add_post_meta( $alpha, 'staticberg_links', wp_get_attachment_url( $attachment_id ) );
	// WordPress keeps the text of the Footnotes block in a field, as JSON with escaped slashes.
	$footnotes = array(
		array(
			'id'      => 'a1',
			'content' => 'See <a href="' . home_url( '/docs/' ) . '">the docs</a>.',
		),
	);
	add_post_meta( get_page_by_path( 'hello-source', OBJECT, 'post' )->ID, 'footnotes', wp_slash( wp_json_encode( $footnotes ) ) );

	$lists = get_page_by_path( 'lists' );
	wp_update_post(
		wp_slash(
			array(
				'ID'           => $lists->ID,
				'post_content' => $lists->post_content . '<!-- wp:query {"queryId":4,"query":{"perPage":5,"postType":"staticberg_book","inherit":false,"exclude":[' . $alpha . '],"parents":[' . $saga . '],"taxQuery":{"include":{"staticberg_genre":[' . $space . ']}}}} --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --></div><!-- /wp:query -->',
			)
		)
	);
	$menu = get_page_by_path( 'main-menu', OBJECT, 'wp_navigation' );
	wp_update_post(
		wp_slash(
			array(
				'ID'           => $menu->ID,
				'post_content' => $menu->post_content
					. '<!-- wp:navigation-link {"label":"One","type":"staticberg_book","id":' . $one . ',"url":"' . get_permalink( $one ) . '","kind":"post-type"} /-->'
					. '<!-- wp:navigation-link {"label":"Fiction","type":"staticberg_genre","id":' . $fiction . ',"url":"' . get_term_link( $fiction, 'staticberg_genre' ) . '","kind":"taxonomy"} /-->',
			)
		)
	);
}

/**
 * Checks the portable form of the custom post type items and terms.
 *
 * @param array<string, string> $files  Hash of every exported file by path.
 * @param string                $export Exported source directory.
 */
function staticberg_source_test_assert_types_exported( array $files, string $export ): void {
	$read  = static fn( string $path ): string => SourceFilesystem::read_file( $export . '/' . $path );
	$alpha = $read( 'content/types/staticberg_book/alpha.html' );
	foreach ( array( "meta:\n", "  staticberg_price: 12.5\n", "  staticberg_in_print: true\n", '  staticberg_links: [/docs/, public/media/' ) as $expected ) {
		staticberg_source_test_assert( str_contains( $alpha, $expected ), 'A custom field was not exported as ' . $expected . ': ' . $alpha );
	}
	$post = $read( 'content/posts/hello-source.html' );
	staticberg_source_test_assert( str_contains( $post, 'footnotes:' ) && str_contains( $post, 'href=\\"/docs/\\"' ), 'Footnotes were not exported with portable links: ' . $post );
	foreach ( array( 'alpha', 'series', 'series/one', 'untitled' ) as $path ) {
		staticberg_source_test_assert( isset( $files[ 'content/types/staticberg_book/' . $path . '.html' ] ), 'A custom post type item was not exported: ' . $path );
	}
	$alpha = $read( 'content/types/staticberg_book/alpha.html' );
	foreach ( array( 'categories: [news]', 'terms: { staticberg_genre: [sci-fi] }', 'featuredImage: public/media/', 'href="/docs/"' ) as $expected ) {
		staticberg_source_test_assert( str_contains( $alpha, $expected ), 'A custom post type item lacks ' . $expected . ': ' . $alpha );
	}
	staticberg_source_test_assert( str_contains( $read( 'content/posts/hello-source.html' ), 'terms: { staticberg_genre: [sci-fi] }' ), 'A custom taxonomy term of a post was not exported.' );
	$genres = json_decode( $read( '.staticberg/taxonomies.json' ), true )['taxonomies']['staticberg_genre'] ?? array();
	staticberg_source_test_assert( array( 'sci-fi', 'space' ) === array_column( $genres, 'slug' ) && 'sci-fi' === $genres[1]['parent'] && 'Science "fiction"' === $genres[0]['name'], 'The custom taxonomy was not exported with its hierarchy.' );
	staticberg_source_test_assert( str_contains( $read( 'content/pages/lists.html' ), '"exclude":["type.staticberg_book:alpha"],"parents":["type.staticberg_book:series"],"taxQuery":{"include":{"staticberg_genre":["term.staticberg_genre:space"]}}' ), 'A Query Loop of custom items was not made portable: ' . $read( 'content/pages/lists.html' ) );
	$menu = json_decode( $read( '.staticberg/navigation.json' ), true )['menus'][0]['content'];
	staticberg_source_test_assert( str_contains( $menu, '"id":"type.staticberg_book:series/one"' ) && str_contains( $menu, '"id":"term.staticberg_genre:sci-fi"' ), 'Menu links to a custom item and term were not made portable: ' . $menu );
}

/**
 * Checks that the imported references to custom items and terms name the new records.
 */
function staticberg_source_test_assert_types_imported(): void {
	$alpha   = get_page_by_path( 'alpha', OBJECT, 'staticberg_book' );
	$saga    = get_page_by_path( 'series', OBJECT, 'staticberg_book' );
	$one     = get_page_by_path( 'series/one', OBJECT, 'staticberg_book' );
	$fiction = get_term_by( 'slug', 'sci-fi', 'staticberg_genre' );
	$space   = get_term_by( 'slug', 'space', 'staticberg_genre' );
	staticberg_source_test_assert( $alpha && $saga && $one && $one->post_parent === $saga->ID && $space && $space->parent === $fiction->term_id, 'Custom items or terms were not imported with their hierarchy.' );
	staticberg_source_test_assert( has_post_thumbnail( $alpha ) && array( 'space' ) === wp_get_object_terms( $one->ID, 'staticberg_genre', array( 'fields' => 'slugs' ) ), 'A custom item lost its featured image or terms.' );
	$lists = get_page_by_path( 'lists' )->post_content;
	staticberg_source_test_assert( str_contains( $lists, '"exclude":[' . $alpha->ID . '],"parents":[' . $saga->ID . '],"taxQuery":{"include":{"staticberg_genre":[' . $space->term_id . ']}}' ), 'References to custom items in a Query Loop were not resolved: ' . $lists );
	$menu = get_page_by_path( 'main-menu', OBJECT, 'wp_navigation' )->post_content;
	staticberg_source_test_assert( str_contains( $menu, '"id":' . $one->ID . ',' ) && str_contains( $menu, '"id":' . $fiction->term_id . ',' ), 'Menu links to a custom item and term were not resolved: ' . $menu );
}

/**
 * Seeds "site A": nested same-slug pages, terms, media, awkward block markup, and content that must never be exported.
 */
function staticberg_source_test_seed(): void {
	require_once ABSPATH . 'wp-admin/includes/image.php';

	update_option( 'blogname', 'Source "A" \\ site' );
	// Taxonomy and post type rewrites are registered at `init`, so pretty permalinks must be on before this process starts.
	staticberg_source_test_assert( '/%postname%/' === get_option( 'permalink_structure' ), 'Run `npm run test:source`, which enables /%postname%/ permalinks first.' );

	$uploads = wp_upload_dir();
	$file    = $uploads['path'] . '/source-test.png';
	SourceFilesystem::copy_file( dirname( __DIR__, 2 ) . '/fixtures/source/public/media/2026/10/photo.png', $file );
	$attachment_id = wp_insert_attachment(
		array(
			'post_mime_type' => 'image/png',
			'post_title'     => 'source-test',
			'post_status'    => 'inherit',
		),
		$file
	);
	wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $file ) );
	update_post_meta( $attachment_id, '_wp_attachment_image_alt', 'A "test" image' );
	$url = wp_get_attachment_url( $attachment_id );

	$news  = wp_insert_term( 'News', 'category', array( 'slug' => 'news' ) );
	$world = wp_insert_term(
		'World',
		'category',
		array(
			'slug'   => 'world',
			'parent' => $news['term_id'],
		)
	);
	$php   = wp_insert_term( 'PHP', 'post_tag', array( 'slug' => 'php' ) );

	// Same slug under two parents must survive; the posts page and front page are real pages.
	$docs   = staticberg_source_test_insert(
		array(
			'post_type'  => 'page',
			'post_title' => 'Docs',
			'post_name'  => 'docs',
		)
	);
	$guides = staticberg_source_test_insert(
		array(
			'post_type'  => 'page',
			'post_title' => 'Guides',
			'post_name'  => 'guides',
		)
	);
	// Created with the other top-level pages, as import does, so both sites list routes in the same ID order; its content comes later.
	$lists = staticberg_source_test_insert(
		array(
			'post_type'  => 'page',
			'post_title' => 'Lists',
			'post_name'  => 'lists',
		)
	);
	foreach ( array( $docs, $guides ) as $parent_id ) {
		staticberg_source_test_insert(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Install',
				'post_name'    => 'install',
				'post_parent'  => $parent_id,
				'post_content' => '<!-- wp:paragraph --><p>Install under ' . $parent_id . '</p><!-- /wp:paragraph -->',
			)
		);
	}
	$front = staticberg_source_test_insert(
		array(
			'post_type'  => 'page',
			'post_title' => 'Home',
			'post_name'  => 'home',
		)
	);
	update_option( 'show_on_front', 'page' );
	update_option( 'page_on_front', $front );

	$image_block = '<!-- wp:image {"id":' . $attachment_id . ',"sizeSlug":"large"} --><figure class="wp-block-image size-large"><img src="' . $url . '" alt="A &quot;test&quot; image" class="wp-image-' . $attachment_id . '"/></figure><!-- /wp:image -->';
	$post_id     = staticberg_source_test_insert(
		array(
			'post_title'    => 'Hello source',
			'post_name'     => 'hello-source',
			'post_content'  => $image_block . '<!-- wp:paragraph {"className":"a \\"quoted\\" \\\\ name"} --><p class="a &quot;quoted&quot; \\ name">Back\\slash "quotes"</p><!-- /wp:paragraph --><!-- wp:paragraph --><p><a href="' . home_url( '/docs/' ) . '">Docs</a></p><!-- /wp:paragraph -->',
			'post_category' => array( $world['term_id'] ),
			'tags_input'    => array( 'php' ),
		)
	);
	set_post_thumbnail( $post_id, $attachment_id );
	stick_post( $post_id );
	set_post_format( $post_id, 'aside' );

	// IDs nested in block attributes: post lists filtered by term, page and post, and a gallery saved before WordPress 5.9.
	$template = '<!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template -->';
	wp_update_post(
		array(
			'ID'           => $lists,
			'post_content' => '<!-- wp:latest-posts {"categories":[{"id":' . $world['term_id'] . ',"value":"World"}]} /-->'
				. '<!-- wp:query {"queryId":1,"query":{"perPage":5,"postType":"post","inherit":false,"taxQuery":{"category":[' . $world['term_id'] . ']}}} --><div class="wp-block-query">' . $template . '</div><!-- /wp:query -->'
				. '<!-- wp:query {"queryId":2,"query":{"perPage":5,"postType":"post","inherit":false,"exclude":[' . $post_id . '],"taxQuery":{"include":{"post_tag":[' . $php['term_id'] . ']}}}} --><div class="wp-block-query">' . $template . '</div><!-- /wp:query -->'
				. '<!-- wp:query {"queryId":3,"query":{"perPage":5,"postType":"page","inherit":false,"parents":[' . $docs . ']}} --><div class="wp-block-query">' . $template . '</div><!-- /wp:query -->'
				. '<!-- wp:gallery {"ids":[' . $attachment_id . '],"linkTo":"none"} --><figure class="wp-block-gallery columns-1"><ul class="blocks-gallery-grid"><li class="blocks-gallery-item"><figure><img src="' . $url . '" alt="" data-id="' . $attachment_id . '" class="wp-image-' . $attachment_id . '"/></figure></li></ul></figure><!-- /wp:gallery -->',
		)
	);

	staticberg_source_test_seed_design( $attachment_id, $docs, $world['term_id'], $post_id, $front );
}

/**
 * Creates a design record of a block theme, as the Site Editor does.
 *
 * @param string               $post_type Either `wp_template` or `wp_template_part`.
 * @param string               $slug      Slug.
 * @param string               $content   Block markup.
 * @param array<string, mixed> $extra     More `wp_insert_post()` arguments, and `area` for a part.
 * @return int Post ID.
 */
function staticberg_source_test_template( string $post_type, string $slug, string $content, array $extra = array() ): int {
	$area    = $extra['area'] ?? '';
	$post_id = staticberg_source_test_insert(
		array(
			'post_type'    => $post_type,
			'post_name'    => $slug,
			'post_title'   => ucfirst( $slug ),
			'post_content' => $content,
		) + array_diff_key( $extra, array( 'area' => 1 ) )
	);
	wp_set_object_terms( $post_id, get_stylesheet(), 'wp_theme' );
	if ( 'wp_template_part' === $post_type ) {
		wp_set_object_terms( $post_id, '' === $area ? 'uncategorized' : $area, 'wp_template_part_area' );
	}

	return $post_id;
}

/**
 * Installs two Font Library fonts the way WordPress's REST endpoints store them, and returns the entry that activates one.
 *
 * Inter has a local file per face and one face with an external fallback; Lora is installed but not active.
 *
 * @return array<string, mixed> The `custom` font family entry that global styles use to activate Inter.
 */
function staticberg_source_test_seed_fonts(): array {
	$directory = wp_font_dir();
	$install   = static function ( int $family_id, array $settings, array $files ) use ( $directory ): void {
		foreach ( $files as $name => $bytes ) {
			SourceFilesystem::write_file( $directory['path'] . '/' . $name, $bytes );
		}
		$title   = WP_Font_Utils::get_font_face_slug( $settings );
		$face_id = staticberg_source_test_insert(
			array(
				'post_type'    => 'wp_font_face',
				'post_parent'  => $family_id,
				'post_title'   => $title,
				'post_name'    => sanitize_title( $title ),
				'post_content' => wp_json_encode( $settings ),
			)
		);
		foreach ( array_keys( $files ) as $name ) {
			add_post_meta( $face_id, '_wp_font_face_file', $name );
		}
	};

	$inter = staticberg_source_test_insert(
		array(
			'post_type'    => 'wp_font_family',
			'post_title'   => 'Inter',
			'post_name'    => 'inter',
			'post_content' => wp_json_encode(
				array(
					'fontFamily' => 'Inter, sans-serif',
					'preview'    => 'https://s.w.org/images/fonts/inter.svg',
				)
			),
		)
	);
	$faces = array(
		array(
			'fontFamily' => 'Inter',
			'fontStyle'  => 'normal',
			'fontWeight' => '400',
			'src'        => $directory['url'] . '/inter-400.woff2',
		),
		array(
			'fontFamily'   => 'Inter',
			'fontStyle'    => 'normal',
			'fontWeight'   => '700',
			'fontDisplay'  => 'swap',
			'unicodeRange' => 'U+0000-00FF',
			'src'          => array( $directory['url'] . '/inter-700.woff2', 'https://fonts.example/inter-700.woff' ),
		),
	);
	$install( $inter, $faces[0], array( 'inter-400.woff2' => "wOF2 regular\0" ) );
	$install( $inter, $faces[1], array( 'inter-700.woff2' => "wOF2 bold\0" ) );

	$lora = staticberg_source_test_insert(
		array(
			'post_type'    => 'wp_font_family',
			'post_title'   => 'Lora "serif"',
			'post_name'    => 'lora',
			'post_content' => wp_json_encode( array( 'fontFamily' => 'Lora, serif' ) ),
		)
	);
	$install(
		$lora,
		array(
			'fontFamily' => 'Lora',
			'fontStyle'  => 'italic',
			'fontWeight' => '400',
			'src'        => $directory['url'] . '/lora-italic.ttf',
		),
		array( 'lora-italic.ttf' => "ttf italic\0" )
	);

	// Activating a font copies its faces into global styles, as the editor does.
	return array(
		'name'       => 'Inter',
		'slug'       => 'inter',
		'fontFamily' => 'Inter, sans-serif',
		'fontFace'   => array(
			array_merge( $faces[0], array( 'src' => array( $faces[0]['src'] ) ) ),
			$faces[1],
		),
	);
}

/**
 * Seeds the design of site A: logo, site icon, patterns, a menu, templates, parts, and global styles, all using database IDs.
 *
 * @param int $attachment_id Attachment ID of the shared test image, used as the logo and inside patterns and styles.
 * @param int $docs_page     ID of the Docs page.
 * @param int $category_id   Term ID of the World category.
 * @param int $post_id       ID of the post that shows a synced pattern.
 * @param int $front_page    ID of the front page, which gets a custom template.
 */
function staticberg_source_test_seed_design( int $attachment_id, int $docs_page, int $category_id, int $post_id, int $front_page ): void {
	require_once ABSPATH . 'wp-admin/includes/class-wp-site-icon.php';

	// The site icon is a cropped copy that WordPress hides from the media library and gives extra sizes.
	$uploads   = wp_upload_dir();
	$icon_file = $uploads['path'] . '/cropped-icon.png';
	imagepng( imagecreatetruecolor( 512, 512 ), $icon_file );
	$icon_id = wp_insert_attachment(
		array(
			'post_mime_type' => 'image/png',
			'post_title'     => 'cropped-icon',
			'post_status'    => 'inherit',
		),
		$icon_file
	);
	update_post_meta( $icon_id, '_wp_attachment_context', 'site-icon' );
	$icon_sizes = array( new WP_Site_Icon(), 'additional_sizes' );
	add_filter( 'intermediate_image_sizes_advanced', $icon_sizes );
	wp_update_attachment_metadata( $icon_id, wp_generate_attachment_metadata( $icon_id, $icon_file ) );
	remove_filter( 'intermediate_image_sizes_advanced', $icon_sizes );
	update_option( 'site_icon', $icon_id );
	update_option( 'site_logo', $attachment_id );

	$image_url = wp_get_attachment_url( $attachment_id );
	wp_insert_term(
		'Banners "big"',
		'wp_pattern_category',
		array(
			'slug'        => 'banners',
			'description' => 'Big & bold',
		)
	);
	$hero = staticberg_source_test_insert(
		array(
			'post_type'    => 'wp_block',
			'post_name'    => 'hero',
			'post_title'   => 'Hero "banner"',
			'post_excerpt' => 'A hero.',
			'post_content' => '<!-- wp:image {"id":' . $attachment_id . ',"sizeSlug":"large"} --><figure class="wp-block-image size-large"><img src="' . $image_url . '" alt="" class="wp-image-' . $attachment_id . '"/></figure><!-- /wp:image -->',
		)
	);
	wp_set_object_terms( $hero, array( 'banners' ), 'wp_pattern_category' );
	$callout = staticberg_source_test_insert(
		array(
			'post_type'    => 'wp_block',
			'post_name'    => 'callout',
			'post_title'   => 'Callout',
			'post_content' => '<!-- wp:paragraph {"className":"a \\"q\\" \\\\ b"} --><p class="a &quot;q&quot; \\ b">Back\\slash</p><!-- /wp:paragraph -->',
		)
	);
	update_post_meta( $callout, 'wp_pattern_sync_status', 'unsynced' );
	// A partially synced pattern is a synced one whose blocks can be overridden where it is used.
	$byline = staticberg_source_test_insert(
		array(
			'post_type'    => 'wp_block',
			'post_name'    => 'byline',
			'post_title'   => 'Byline',
			'post_content' => '<!-- wp:paragraph {"metadata":{"bindings":{"__default":{"source":"core/pattern-overrides"}},"name":"Byline text"}} --><p>By staff</p><!-- /wp:paragraph --><!-- wp:block {"ref":' . $hero . '} /-->',
		)
	);
	staticberg_source_test_insert(
		array(
			'post_type'    => 'wp_navigation',
			'post_name'    => 'main-menu',
			'post_title'   => 'Main menu',
			'post_content' => '<!-- wp:navigation-link {"label":"Docs","type":"page","id":' . $docs_page . ',"url":"' . get_permalink( $docs_page ) . '","kind":"post-type"} /-->'
				. '<!-- wp:navigation-submenu {"label":"World","type":"category","id":' . $category_id . ',"url":"' . get_category_link( $category_id ) . '","kind":"taxonomy"} --><!-- wp:navigation-link {"label":"Hello","type":"post","id":' . $post_id . ',"url":"' . get_permalink( $post_id ) . '","kind":"post-type"} /--><!-- /wp:navigation-submenu -->',
		)
	);
	$menu_id = (int) get_page_by_path( 'main-menu', OBJECT, 'wp_navigation' )->ID;
	// Content can use a synced pattern and a menu too.
	wp_update_post(
		wp_slash(
			array(
				'ID'           => $post_id,
				'post_content' => get_post( $post_id )->post_content . '<!-- wp:block {"ref":' . $hero . '} /--><!-- wp:navigation {"ref":' . $menu_id . '} /-->',
			)
		)
	);
	// Editing moved the modified time, which feeds show; import keeps it equal to the publish date, so do the same here.
	global $wpdb;
	$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test setup: wp_update_post() always moves the modified time, which is the thing being reset.
		$wpdb->posts,
		array(
			'post_modified'     => get_post( $post_id )->post_date,
			'post_modified_gmt' => get_post( $post_id )->post_date_gmt,
		),
		array( 'ID' => $post_id )
	);
	clean_post_cache( $post_id );

	staticberg_source_test_template(
		'wp_template',
		'single',
		'<!-- wp:template-part {"slug":"header","theme":"' . get_stylesheet() . '","tagName":"header"} /--><!-- wp:group {"tagName":"main"} --><main class="wp-block-group"><!-- wp:post-title /--><!-- wp:block {"ref":' . $callout . '} /--><!-- wp:post-content /--><!-- wp:block {"ref":' . $byline . '} /--></main><!-- /wp:group --><!-- wp:template-part {"slug":"footer","theme":"' . get_stylesheet() . '","tagName":"footer"} /-->',
		array( 'post_excerpt' => 'Shows one post.' )
	);
	staticberg_source_test_template(
		'wp_template',
		'landing',
		'<!-- wp:template-part {"slug":"header","theme":"' . get_stylesheet() . '"} /--><!-- wp:post-content /-->'
	);
	update_post_meta( $front_page, '_wp_page_template', 'landing' );
	// A template WordPress suggested rather than one the page editor lists, which is stored as a flag.
	$suggested = staticberg_source_test_template( 'wp_template', 'single-post-hello-source', '<!-- wp:post-content /-->' );
	update_post_meta( $suggested, 'is_wp_suggestion', true );
	staticberg_source_test_template(
		'wp_template_part',
		'header',
		'<!-- wp:group {"tagName":"header"} --><header class="wp-block-group"><!-- wp:site-logo {"width":64} /--><!-- wp:site-title /--><!-- wp:navigation {"ref":' . $menu_id . '} /--></header><!-- /wp:group -->',
		array( 'area' => 'header' )
	);
	staticberg_source_test_template( 'wp_template_part', 'sidebar', '<!-- wp:paragraph --><p>Side</p><!-- /wp:paragraph -->' );

	$styles = array(
		'version'                     => 3,
		'isGlobalStylesUserThemeJSON' => true,
		'settings'                    => array(
			'typography' => array( 'fontFamilies' => array( 'custom' => array( staticberg_source_test_seed_fonts() ) ) ),
			'color'      => array(
				'palette' => array(
					'custom' => array(
						array(
							'slug'  => 'brand',
							'color' => '#aa3300',
							'name'  => 'Brand "red"',
						),
					),
				),
			),
		),
		'styles'                      => array(
			'color'      => array( 'background' => 'var:preset|color|brand' ),
			'typography' => array( 'fontFamily' => 'var:preset|font-family|inter' ),
			'background' => array(
				'backgroundImage' => array(
					'url'    => $image_url,
					'id'     => $attachment_id,
					'source' => 'file',
				),
			),
			'blocks'     => array( 'core/paragraph' => array( 'color' => array( 'text' => '#222222' ) ) ),
			'css'        => 'a { background: url(' . $image_url . '); }',
		),
	);
	wp_update_post(
		wp_slash(
			array(
				'ID'           => WP_Theme_JSON_Resolver::get_user_global_styles_post_id(),
				'post_content' => wp_json_encode( $styles ),
			)
		)
	);
	WP_Theme_JSON_Resolver::clean_cached_data();
}

/**
 * Adds content that must never reach public source.
 *
 * It is added after site A is built because password-protected titles legitimately appear in public navigation.
 */
function staticberg_source_test_seed_private(): void {
	staticberg_source_test_insert(
		array(
			'post_title'  => 'Secret draft',
			'post_name'   => 'secret-draft',
			'post_status' => 'draft',
		)
	);
	staticberg_source_test_insert(
		array(
			'post_title'  => 'Secret private',
			'post_name'   => 'secret-private',
			'post_status' => 'private',
		)
	);
	staticberg_source_test_insert(
		array(
			'post_title'    => 'Secret scheduled',
			'post_name'     => 'secret-scheduled',
			'post_status'   => 'future',
			'post_date'     => gmdate( 'Y-m-d H:i:s', time() + YEAR_IN_SECONDS ),
			'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + YEAR_IN_SECONDS ),
		)
	);
	staticberg_source_test_insert(
		array(
			'post_type'   => 'staticberg_book',
			'post_title'  => 'Secret book',
			'post_name'   => 'secret-book',
			'post_status' => 'draft',
		)
	);
	staticberg_source_test_insert(
		array(
			'post_title'    => 'Secret password',
			'post_name'     => 'secret-password',
			'post_password' => 'hunter2',
		)
	);
}

/**
 * Checks that the exported source carries the design in portable form: no database IDs and no authoring URL.
 *
 * @param array<string, string> $files  Hash of every exported file by path.
 * @param string                $export Exported source directory.
 */
function staticberg_source_test_assert_design_exported( array $files, string $export ): void {
	foreach ( array( '.staticberg/templates.json', '.staticberg/templates/single.html', '.staticberg/templates/landing.html', '.staticberg/parts/header.html', '.staticberg/parts/sidebar.html', '.staticberg/patterns.json', '.staticberg/navigation.json', '.staticberg/global-styles.json', '.staticberg/fonts.json', 'public/design/fonts/inter-400.woff2', 'public/design/fonts/inter-700.woff2', 'public/design/fonts/lora-italic.ttf' ) as $path ) {
		staticberg_source_test_assert( isset( $files[ $path ] ), 'The export is missing ' . $path . '.' );
	}
	$read = static fn( string $path ): string => SourceFilesystem::read_file( $export . '/' . $path );

	staticberg_source_test_assert( str_contains( $read( '.staticberg/parts/header.html' ), '"ref":"navigation:main-menu"' ), 'A menu reference in a part was not made portable.' );
	staticberg_source_test_assert( str_contains( $read( '.staticberg/templates/single.html' ), '"ref":"pattern:callout"' ), 'A pattern reference in a template was not made portable.' );
	staticberg_source_test_assert( str_contains( $read( 'content/posts/hello-source.html' ), '"ref":"pattern:hero"' ), 'A pattern reference in a post was not made portable.' );
	staticberg_source_test_assert( str_contains( $read( 'content/posts/hello-source.html' ), "sticky: true\nformat: aside\n" ), 'The sticky state and post format were not exported.' );
	foreach ( array( '\\"id\\":\\"page:docs\\"', '\\"id\\":\\"category:world\\"', '\\"id\\":\\"post:hello-source\\"' ) as $reference ) {
		staticberg_source_test_assert( str_contains( $read( '.staticberg/navigation.json' ), $reference ), 'The menu does not contain ' . $reference . '.' );
	}
	$styles = $read( '.staticberg/global-styles.json' );
	staticberg_source_test_assert( str_contains( $styles, '"id": "public/media/' ) && ! str_contains( $styles, 'isGlobalStylesUserThemeJSON' ), 'Global styles were not exported in portable native form.' );
	// Fonts are files in the fonts directory, not attachments: both the installed families and the activation in global styles point at them.
	$fonts = $read( '.staticberg/fonts.json' );
	staticberg_source_test_assert( str_contains( $fonts, '"src": "public/design/fonts/inter-400.woff2"' ) && str_contains( $fonts, '"public/design/fonts/inter-700.woff2",' ) && str_contains( $fonts, '"https://fonts.example/inter-700.woff"' ), 'Font sources were not made portable, or an external one was changed.' );
	staticberg_source_test_assert( str_contains( $fonts, '"name": "Lora \\"serif\\""' ) && str_contains( $styles, '"public/design/fonts/inter-400.woff2"' ), 'An installed font that is not active, or the activation of one, was not exported.' );
	staticberg_source_test_assert( str_contains( $read( '.staticberg/site.json' ), '"logo": "public/media/' ) && str_contains( $read( '.staticberg/site.json' ), '"icon": "public/media/' ), 'The logo and site icon were not exported.' );
	staticberg_source_test_assert( 'landing' === Staticberg\Source\ContentDocument::parse( 'page', 'home', $read( 'content/pages/home.html' ) )->template, 'The custom page template was not exported.' );
	$lists = $read( 'content/pages/lists.html' );
	foreach ( array( '"categories":[{"id":"category:world","value":"World"}]', '"taxQuery":{"category":["category:world"]}', '"exclude":["post:hello-source"],"taxQuery":{"include":{"post_tag":["tag:php"]}}', '"parents":["page:docs"]', '{"ids":["public/media/', 'data-id="public/media/' ) as $reference ) {
		staticberg_source_test_assert( str_contains( $lists, $reference ), 'A nested reference was not made portable: ' . $reference . ' in ' . $lists );
	}

	// Nothing the authoring site chose to call itself, and no number that is a database ID, may reach source.
	$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	foreach ( $files as $path => $unused ) {
		if ( preg_match( '/\.(html|json)$/', $path ) ) {
			staticberg_source_test_assert( ! str_contains( $read( $path ), $host ), 'The authoring URL leaked into ' . $path . '.' );
			staticberg_source_test_assert( ! preg_match( '/"(?:ref|parentPageID)":\d/', $read( $path ) ), 'A database ID leaked into ' . $path . '.' );
		}
	}
}

/**
 * Checks that import rebuilt the design with this site's own IDs.
 */
function staticberg_source_test_assert_design_imported(): void {
	$post = get_page_by_path( 'hello-source', OBJECT, 'post' );
	staticberg_source_test_assert( is_sticky( $post->ID ) && 'aside' === get_post_format( $post ), 'The sticky state or post format was not imported.' );
	$theme  = get_stylesheet();
	$single = get_block_template( $theme . '//single', 'wp_template' );
	staticberg_source_test_assert( $single instanceof WP_Block_Template && 'custom' === $single->source && 'Shows one post.' === $single->description, 'The customized template was not imported.' );
	$header = get_block_template( $theme . '//header', 'wp_template_part' );
	staticberg_source_test_assert( $header instanceof WP_Block_Template && 'header' === $header->area, 'The template part or its area was not imported.' );
	staticberg_source_test_assert( 'uncategorized' === get_block_template( $theme . '//sidebar', 'wp_template_part' )->area, 'A part without an area is not uncategorized.' );

	$menu = get_page_by_path( 'main-menu', OBJECT, 'wp_navigation' );
	$docs = get_page_by_path( 'docs' );
	staticberg_source_test_assert( str_contains( $menu->post_content, '"id":' . $docs->ID . ',' ) && str_contains( $header->content, '"ref":' . $menu->ID . '}' ), 'Menu references were not resolved to this site\'s IDs.' );

	// Nested references in content, resolved to this site's IDs in WordPress's own encoding.
	$lists = get_page_by_path( 'lists' )->post_content;
	$world = get_term_by( 'slug', 'world', 'category' )->term_id;
	$image = (int) get_page_by_path( 'source-test', OBJECT, 'attachment' )->ID;
	foreach ( array(
		'"categories":[{"id":' . $world . ',"value":"World"}]',
		'"taxQuery":{"category":[' . $world . ']}',
		'"exclude":[' . get_page_by_path( 'hello-source', OBJECT, 'post' )->ID . '],"taxQuery":{"include":{"post_tag":[' . get_term_by( 'slug', 'php', 'post_tag' )->term_id . ']}}',
		'"parents":[' . $docs->ID . ']',
		'{"ids":[' . $image . '],"linkTo":"none"}',
		'data-id="' . $image . '" class="wp-image-' . $image . '"',
	) as $expected ) {
		staticberg_source_test_assert( str_contains( $lists, $expected ), 'A nested reference was not resolved: ' . $expected . ' in ' . $lists );
	}
	$hero = get_page_by_path( 'hero', OBJECT, 'wp_block' );
	staticberg_source_test_assert( str_contains( get_page_by_path( 'hello-source', OBJECT, 'post' )->post_content, '"ref":' . $hero->ID . '}' ), 'A pattern reference in a post was not resolved.' );
	staticberg_source_test_assert( 'unsynced' === get_post_meta( get_page_by_path( 'callout', OBJECT, 'wp_block' )->ID, 'wp_pattern_sync_status', true ) && '' === get_post_meta( $hero->ID, 'wp_pattern_sync_status', true ), 'Pattern sync status was not imported.' );
	staticberg_source_test_assert( array( 'banners' ) === wp_get_object_terms( $hero->ID, 'wp_pattern_category', array( 'fields' => 'slugs' ) ), 'Pattern categories were not imported.' );
	staticberg_source_test_assert( 'landing' === get_page_template_slug( get_page_by_path( 'home' ) ), 'The custom page template was not imported.' );
	staticberg_source_test_assert( ! get_block_template( $theme . '//single-post-hello-source', 'wp_template' )->is_custom && get_block_template( $theme . '//landing', 'wp_template' )->is_custom, 'The suggestion flag of a template was not kept.' );

	$logo = (int) get_option( 'site_logo' );
	staticberg_source_test_assert( str_ends_with( (string) get_post_meta( $logo, '_wp_attached_file', true ), 'source-test.png' ), 'The site logo was not imported.' );
	staticberg_source_test_assert( 'site-icon' === get_post_meta( (int) get_option( 'site_icon' ), '_wp_attachment_context', true ) && str_contains( get_site_icon_url( 32 ), '-32x32.png' ), 'The site icon was not imported with its sizes.' );

	// Installed fonts: records WordPress lists, files in its fonts directory, and the meta that deletes the files with the face.
	$fonts_dir = wp_get_font_dir();
	$inter     = get_page_by_path( 'inter', OBJECT, 'wp_font_family' );
	$lora      = get_page_by_path( 'lora', OBJECT, 'wp_font_family' );
	staticberg_source_test_assert( $inter instanceof WP_Post && $lora instanceof WP_Post && 'Lora "serif"' === $lora->post_title, 'Font Library families were not imported.' );
	$faces = get_posts(
		array(
			'post_type'   => 'wp_font_face',
			'post_parent' => $inter->ID,
			'numberposts' => -1,
			'orderby'     => 'ID',
			'order'       => 'ASC',
		)
	);
	staticberg_source_test_assert( 2 === count( $faces ) && 'inter;normal;400;100%;u+0-10ffff' === strtolower( $faces[0]->post_title ), 'Font faces were not imported with the title WordPress gives them.' );
	$bold = json_decode( $faces[1]->post_content, true );
	staticberg_source_test_assert( array( $fonts_dir['baseurl'] . '/inter-700.woff2', 'https://fonts.example/inter-700.woff' ) === $bold['src'] && array( 'inter-700.woff2' ) === get_post_meta( $faces[1]->ID, '_wp_font_face_file', false ), 'A face\'s sources or file record were not imported.' );
	staticberg_source_test_assert( "wOF2 bold\0" === SourceFilesystem::read_file( $fonts_dir['basedir'] . '/inter-700.woff2' ) && is_file( $fonts_dir['basedir'] . '/lora-italic.ttf' ), 'Font files were not copied into the fonts directory.' );
	$active = wp_get_global_settings( array( 'typography', 'fontFamilies', 'custom' ) );
	staticberg_source_test_assert( 'inter' === ( $active[0]['slug'] ?? '' ) && array( $fonts_dir['baseurl'] . '/inter-400.woff2' ) === $active[0]['fontFace'][0]['src'], 'The activated font does not point at this site\'s fonts directory.' );

	// The stored record, because WordPress's sanitized view of it drops properties it does not know.
	$styles = json_decode( WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme() )['post_content'], true );
	$image  = $styles['styles']['background']['backgroundImage'];
	staticberg_source_test_assert( 'var:preset|color|brand' === $styles['styles']['color']['background'] && $image['id'] === $logo && wp_get_attachment_url( $logo ) === $image['url'], 'Global styles were not imported with this site\'s media.' );
}

/**
 * Copies an exported source and changes some of its files.
 *
 * @param string                $base    Exported source directory.
 * @param string                $target  New directory for the copy.
 * @param array<string, string> $changes Replacement contents by path; a path that does not exist is added.
 */
function staticberg_source_test_variant( string $base, string $target, array $changes ): void {
	foreach ( SourceFilesystem::list_files( $base ) as $relative => $absolute ) {
		SourceFilesystem::copy_file( $absolute, $target . '/' . $relative );
	}
	foreach ( $changes as $path => $contents ) {
		SourceFilesystem::write_file( $target . '/' . $path, $contents );
	}
}

/**
 * Edits one exported file's text.
 *
 * @param string $base    Exported source directory.
 * @param string $path    File to edit.
 * @param string $search  Text that must occur in the file.
 * @param string $replace Replacement.
 * @return string Edited contents.
 */
function staticberg_source_test_edit( string $base, string $path, string $search, string $replace ): string {
	$contents = SourceFilesystem::read_file( $base . '/' . $path );
	staticberg_source_test_assert( str_contains( $contents, $search ), $path . ' does not contain ' . $search );

	return str_replace( $search, $replace, $contents );
}

$staticberg_tmp = trailingslashit( get_temp_dir() ) . 'staticberg-source-test-' . bin2hex( random_bytes( 6 ) );
SourceFilesystem::make_directory( $staticberg_tmp );
// The helpers save a project address for the run, and every export records it. Some checks below change it; the site's
// own is put back by the helpers when the process ends.
const STATICBERG_SOURCE_TEST_ADDRESS = 'https://example.org/project/';

$staticberg_types_plugin = staticberg_source_test_register_types();

try {
	staticberg_source_test_assert( current_user_can( 'unfiltered_html' ), 'Run this test as an administrator (--user=admin).' );
	staticberg_source_test_wipe();
	staticberg_source_test_seed();
	staticberg_source_test_seed_types( (int) get_page_by_path( 'source-test', OBJECT, 'attachment' )->ID );

	// Site A: export, check what was left out, and build.
	$build_a = staticberg_source_test_build( $staticberg_tmp . '/build-a' );
	// The active Font Library font is part of the built site: its files are collected and the page declares them.
	staticberg_source_test_assert( 2 === count( preg_grep( '#/fonts/inter-(?:400|700)\.woff2$#', array_keys( $build_a ) ) ), 'The built site does not contain the active font files: ' . implode( ', ', array_keys( $build_a ) ) );
	staticberg_source_test_assert( str_contains( $build_a['index.html'] ?? '', 'font-family:Inter' ) || str_contains( $build_a['index.html'] ?? '', 'font-family: Inter' ), 'The built page does not declare the active font.' );
	// Rendering the theme header created WordPress's automatic navigation menu, which must not block export.
	staticberg_source_test_assert( array() !== get_posts( array( 'post_type' => 'wp_navigation' ) ), 'Building did not create the automatic navigation menu.' );
	staticberg_source_test_seed_private();
	$export_a = $staticberg_tmp . '/a';
	// With nothing recorded and no request, the theme is assumed to be from WordPress.org, said so, and not remembered.
	delete_option( 'staticberg_themes' );
	$summary = ( new SourceExporter() )->export( $export_a );
	staticberg_source_test_assert( 1 === count( preg_grep( '/--theme-source/', $summary['warnings'] ) ), 'An assumed theme source was not reported.' );
	// The active Inter has an external fallback file; the installed but inactive Lora is not loaded by the site, so it is not reported.
	staticberg_source_test_assert( array( 'The font "Inter" loads files from fonts.example, which are not copied into source. The published site will depend on that server.' ) === array_values( preg_grep( '/^The font /', $summary['warnings'] ) ), 'The external font was not reported exactly once: ' . implode( ' | ', $summary['warnings'] ) );
	staticberg_source_test_assert( 'wordpress.org' === Staticberg\Source\SiteSettingsDocument::parse_theme( Staticberg\Source\SourceFilesystem::read_file( $export_a . '/.staticberg/site.json' ) )->source, 'The assumed theme source is not wordpress.org.' ); // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- The source format's literal identifier, not prose.
	staticberg_source_test_assert( false === get_option( 'staticberg_themes' ), 'An assumed theme source was remembered.' );
	$files_a = staticberg_source_test_hashes( $export_a );
	staticberg_source_test_assert( array() === array_filter( array_keys( $files_a ), static fn( string $path ): bool => str_contains( $path, 'secret' ) ), 'Draft, private, scheduled, or password-protected content was exported.' );
	staticberg_source_test_assert( isset( $files_a['content/pages/docs/install.html'], $files_a['content/pages/guides/install.html'] ), 'Same-slug pages under different parents did not both export.' );
	$old_page_id = get_page_by_path( 'docs/install' )->ID;
	staticberg_source_test_assert_design_exported( $files_a, $export_a );
	staticberg_source_test_assert_types_exported( $files_a, $export_a );
	staticberg_source_test_assert( 4 === $summary['items'] && 2 === $summary['terms'], 'Custom items and terms were not counted.' );
	staticberg_source_test_assert( 1 === count( preg_grep( '/"staticberg_book" items have custom fields .*: isbn\./', $summary['warnings'] ) ), 'Custom fields left out were not reported by name: ' . implode( ' | ', $summary['warnings'] ) );
	staticberg_source_test_assert( 1 === count( preg_grep( '/whole numbers.*: staticberg_related\./', $summary['warnings'] ) ), 'A field that may hold an ID was not reported: ' . implode( ' | ', $summary['warnings'] ) );
	staticberg_source_test_assert( isset( $build_a['staticberg_book/alpha/index.html'] ), 'The build of site A has no custom item pages: ' . implode( ', ', array_keys( $build_a ) ) );

	// Site B: import into an empty site; IDs are new, and the source and the built site must be equivalent.
	staticberg_source_test_wipe();
	// Viewing a new site creates the same menu, which must not make the site count as having content.
	WP_Navigation_Fallback::get_fallback();
	$result = staticberg_source_test_import_code( $export_a );
	staticberg_source_test_assert( '' === $result, 'Importing into an empty site failed: ' . $result );
	staticberg_source_test_assert( get_page_by_path( 'docs/install' )->ID !== $old_page_id, 'Imported records unexpectedly kept their old IDs.' );
	staticberg_source_test_assert_design_imported();
	staticberg_source_test_assert_types_imported();
	$book = get_page_by_path( 'alpha', OBJECT, 'staticberg_book' )->ID;
	staticberg_source_test_assert( 'Ursula "U" \\ Vale' === get_post_meta( $book, 'staticberg_author', true ) && '12.5' === get_post_meta( $book, 'staticberg_price', true ) && '1' === get_post_meta( $book, 'staticberg_in_print', true ), 'Custom field values were not imported.' );
	$links = get_post_meta( $book, 'staticberg_links', false );
	staticberg_source_test_assert( 2 === count( $links ) && '/docs/' === $links[0] && str_starts_with( $links[1], wp_get_upload_dir()['baseurl'] . '/' ), 'A field with several values was not imported: ' . implode( ', ', $links ) );
	$notes = json_decode( get_post_meta( get_page_by_path( 'hello-source', OBJECT, 'post' )->ID, 'footnotes', true ), true );
	staticberg_source_test_assert( 'See <a href="/docs/">the docs</a>.' === ( $notes[0]['content'] ?? '' ), 'Footnotes were not imported.' );
	staticberg_source_test_assert( wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ) === 'Source "A" \\ site', 'The site title with quotes and a backslash did not survive.' );
	$export_b = $staticberg_tmp . '/b';
	( new SourceExporter() )->export( $export_b );
	staticberg_source_test_assert( staticberg_source_test_hashes( $export_b ) === $files_a, 'Export, import, export did not reproduce the same source.' );
	$build_b = staticberg_source_test_build( $staticberg_tmp . '/build-b' );
	staticberg_source_test_assert_same_build( $build_a, $build_b );

	// ZIP round trip.
	$zip = $staticberg_tmp . '/source.zip';
	( new SourceExporter() )->export( $zip );
	staticberg_source_test_wipe();
	$result = staticberg_source_test_import_code( $zip );
	staticberg_source_test_assert( '' === $result, 'Importing a ZIP failed: ' . $result );
	( new SourceExporter() )->export( $staticberg_tmp . '/c' );
	staticberg_source_test_assert( staticberg_source_test_hashes( $staticberg_tmp . '/c' ) === $files_a, 'The ZIP round trip changed the source.' );

	// A type that nothing registers is refused before the site changes, naming the file.
	staticberg_source_test_wipe();
	$types_counts = ( new SourceImporter() )->check( $export_a )['counts'];
	staticberg_source_test_assert( 4 === $types_counts['items'] && 2 === $types_counts['terms'], 'The preview did not count custom items and terms.' );
	unregister_post_type( 'staticberg_book' );
	$result = staticberg_source_test_import_code( $export_a );
	staticberg_source_test_types();
	staticberg_source_test_assert( str_starts_with( $result, 'missing_type|content/types/staticberg_book/' ), 'An unregistered post type was not refused: ' . $result );
	staticberg_source_test_assert(
		array() === get_posts(
			array(
				'post_type'   => array( 'post', 'page', 'staticberg_book' ),
				'numberposts' => -1,
			)
		),
		'A refused import changed the site.'
	);

	// So is a custom field that nothing registers.
	unregister_post_meta( 'staticberg_book', 'staticberg_price' );
	$result = staticberg_source_test_import_code( $export_a );
	staticberg_source_test_types();
	staticberg_source_test_assert( str_starts_with( $result, 'missing_field|content/types/staticberg_book/' ), 'An unregistered custom field was not refused: ' . $result );
	staticberg_source_test_assert( array() === get_posts( array( 'post_type' => 'staticberg_book' ) ), 'A refused import changed the site.' );

	// Authoring URLs never reach source: importing under a different site URL, here a WordPress in a subfolder, gives
	// the same source, no stale URLs, and links that stay inside the subfolder.
	$authoring_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	staticberg_source_test_assert( ! str_contains( SourceFilesystem::read_file( $export_a . '/content/posts/hello-source.html' ), $authoring_host ), 'The authoring URL leaked into exported content.' );
	$other_url = static fn(): string => 'https://other.example/wp';
	staticberg_source_test_wipe();
	// The uploads URL derives from the WP_CONTENT_URL constant, so move it to the other host explicitly.
	$other_uploads = static function ( array $dirs ): array {
		foreach ( array( 'url', 'baseurl' ) as $key ) {
			$dirs[ $key ] = preg_replace( '#^https?://[^/]+#', 'https://other.example/wp', $dirs[ $key ] );
		}
		return $dirs;
	};
	add_filter( 'pre_option_home', $other_url );
	add_filter( 'pre_option_siteurl', $other_url );
	add_filter( 'upload_dir', $other_uploads );
	try {
		$result = staticberg_source_test_import_code( $export_a );
		staticberg_source_test_assert( '' === $result, 'Importing under another site URL failed: ' . $result );
		$content = get_page_by_path( 'hello-source', OBJECT, 'post' )->post_content;
		staticberg_source_test_assert( ! str_contains( $content, $authoring_host ) && str_contains( $content, 'https://other.example/' ), 'Imported content does not use the new site URL.' );
		staticberg_source_test_assert( str_contains( $content, 'href="/wp/docs/"' ), 'A link to a page of the site does not include the subfolder: ' . $content );
		$notes = (string) get_post_meta( get_page_by_path( 'hello-source', OBJECT, 'post' )->ID, 'footnotes', true );
		staticberg_source_test_assert( str_contains( $notes, '/wp/docs/' ), 'A link in a footnote does not include the subfolder: ' . $notes );
		( new SourceExporter() )->export( $staticberg_tmp . '/d' );
	} finally {
		remove_filter( 'pre_option_home', $other_url );
		remove_filter( 'pre_option_siteurl', $other_url );
		remove_filter( 'upload_dir', $other_uploads );
	}
	staticberg_source_test_assert( staticberg_source_test_hashes( $staticberg_tmp . '/d' ) === $files_a, 'Importing under another site URL changed the source.' );

	// WordPress's untouched sample content is deleted only after confirmation.
	staticberg_source_test_wipe();
	staticberg_source_test_insert(
		array(
			'post_title' => 'Hello world!',
			'post_name'  => 'hello-world',
		)
	);
	$result = staticberg_source_test_import_code( $export_a, false );
	staticberg_source_test_assert( str_starts_with( $result, 'sample_content_present|' ) && null !== get_page_by_path( 'hello-world', OBJECT, 'post' ), 'Sample content was not protected until confirmed: ' . $result );
	$result = staticberg_source_test_import_code( $export_a );
	staticberg_source_test_assert( '' === $result && null === get_page_by_path( 'hello-world', OBJECT, 'post' ), 'Confirmed import did not replace the sample content: ' . $result );

	// Failures name the problem and never import into a site that has content.
	$result = staticberg_source_test_import_code( $export_a );
	staticberg_source_test_assert( str_starts_with( $result, 'site_not_empty|' ), 'Importing into a non-empty site was not refused: ' . $result );

	staticberg_source_test_wipe();
	$missing = $staticberg_tmp . '/missing';
	SourceFilesystem::make_directory( $missing );
	foreach ( $files_a as $relative => $unused ) {
		if ( ! str_starts_with( $relative, 'public/media/' ) && '.staticberg/media.json' !== $relative ) {
			SourceFilesystem::copy_file( $export_a . '/' . $relative, $missing . '/' . $relative );
		}
	}
	$result = staticberg_source_test_import_code( $missing );
	// Pages are checked before posts, so the first file to name is the page that also uses the image.
	staticberg_source_test_assert( str_starts_with( $result, 'missing_reference|content/pages/lists.html' ), 'A missing media file did not name the referencing file: ' . $result );

	$unsupported = $staticberg_tmp . '/unsupported';
	SourceFilesystem::copy_file( $export_a . '/.staticberg/site.json', $unsupported . '/.staticberg/site.json' );
	SourceFilesystem::write_file( $unsupported . '/content/posts/reusable.html', "---\ntitle: Reusable\ndate: '2026-01-01T00:00:00Z'\n---\n<!-- wp:block {\"ref\":5} /-->\n" );
	$result = staticberg_source_test_import_code( $unsupported );
	staticberg_source_test_assert( str_starts_with( $result, 'unsupported_feature|' ) && str_contains( $result, 'reusable.html' ), 'An unsupported block reference did not give a diagnostic naming the file: ' . $result );

	$collision = $staticberg_tmp . '/collision';
	SourceFilesystem::copy_file( $export_a . '/.staticberg/site.json', $collision . '/.staticberg/site.json' );
	SourceFilesystem::write_file( $collision . '/content/posts/Same.html', "---\ntitle: One\ndate: '2026-01-01T00:00:00Z'\n---\n<!-- wp:paragraph --><p>1</p><!-- /wp:paragraph -->\n" );
	SourceFilesystem::write_file( $collision . '/content/posts/same.html', "---\ntitle: Two\ndate: '2026-01-01T00:00:00Z'\n---\n<!-- wp:paragraph --><p>2</p><!-- /wp:paragraph -->\n" );
	$result = staticberg_source_test_import_code( $collision );
	staticberg_source_test_assert( '' !== $result && str_contains( $result, 'ame.html' ), 'A path collision did not name the file: ' . $result );

	// A font whose file is gone cannot be made portable, so export fails naming the fonts file and leaves nothing behind.
	staticberg_source_test_wipe();
	$broken_family = staticberg_source_test_insert(
		array(
			'post_type'    => 'wp_font_family',
			'post_title'   => 'Inter',
			'post_name'    => 'inter',
			'post_content' => '{"fontFamily":"Inter"}',
		)
	);
	staticberg_source_test_insert(
		array(
			'post_type'    => 'wp_font_face',
			'post_parent'  => $broken_family,
			'post_title'   => 'inter;normal;400;100%;u+0-10ffff',
			'post_name'    => 'inter-normal-400',
			'post_content' => wp_json_encode(
				array(
					'fontFamily' => 'Inter',
					'src'        => wp_get_font_dir()['url'] . '/gone.woff2',
				)
			),
		)
	);
	$result = staticberg_source_test_export_code( $staticberg_tmp . '/unsupported-export' );
	staticberg_source_test_assert( str_starts_with( $result, 'missing_reference|' ) && str_contains( $result, '.staticberg/fonts.json' ), 'A missing font file did not fail naming the fonts file: ' . $result );
	staticberg_source_test_assert( ! file_exists( $staticberg_tmp . '/unsupported-export' ), 'A failed export left output behind.' );
	staticberg_source_test_wipe();

	// Design export refuses what it cannot make portable, naming the file.
	$draft_menu = staticberg_source_test_insert(
		array(
			'post_type'    => 'wp_navigation',
			'post_status'  => 'draft',
			'post_title'   => 'Draft menu',
			'post_content' => '<!-- wp:page-list /-->',
		)
	);
	staticberg_source_test_template( 'wp_template', 'index', '<!-- wp:navigation {"ref":' . $draft_menu . '} /-->' );
	$result = staticberg_source_test_export_code( $staticberg_tmp . '/draft-menu' );
	staticberg_source_test_assert( str_starts_with( $result, 'missing_reference|' ) && str_contains( $result, '.staticberg/templates/index.html' ), 'A reference to an unpublished menu did not fail naming the template: ' . $result );
	staticberg_source_test_wipe();
	staticberg_source_test_insert(
		array(
			'post_type'    => 'wp_block',
			'post_name'    => 'shop-link',
			'post_title'   => 'Shop link',
			'post_content' => '<!-- wp:navigation-link {"label":"Shop","type":"product","id":9,"url":"/shop/","kind":"post-type"} /-->',
		)
	);
	$result = staticberg_source_test_export_code( $staticberg_tmp . '/product-link' );
	staticberg_source_test_assert( str_starts_with( $result, 'missing_reference|' ) && str_contains( $result, '.staticberg/patterns.json' ), 'A link to an item that is not exported did not fail naming the patterns file: ' . $result );
	staticberg_source_test_wipe();

	// A menu WordPress made by itself is left out unless markup points at it; then it is part of the design.
	$automatic = staticberg_source_test_insert(
		array(
			'post_type'    => 'wp_navigation',
			'post_name'    => 'navigation',
			'post_title'   => 'Navigation',
			'post_content' => '<!-- wp:page-list /-->',
		)
	);
	( new SourceExporter() )->export( $staticberg_tmp . '/no-automatic' );
	staticberg_source_test_assert( ! file_exists( $staticberg_tmp . '/no-automatic/.staticberg/navigation.json' ), 'An unused automatic menu was exported.' );
	staticberg_source_test_template( 'wp_template_part', 'header', '<!-- wp:navigation {"ref":' . $automatic . '} /-->', array( 'area' => 'header' ) );
	( new SourceExporter() )->export( $staticberg_tmp . '/used-automatic' );
	staticberg_source_test_assert( str_contains( SourceFilesystem::read_file( $staticberg_tmp . '/used-automatic/.staticberg/navigation.json' ), '"slug": "navigation"' ), 'A menu used by a template part was not exported.' );
	staticberg_source_test_wipe();

	// Customizations of a theme that is not active are reported, not silently dropped.
	$inactive = staticberg_source_test_insert(
		array(
			'post_type'    => 'wp_template',
			'post_name'    => 'single',
			'post_title'   => 'Other',
			'post_content' => '<!-- wp:post-content /-->',
		)
	);
	wp_set_object_terms( $inactive, 'twentytwentyfour', 'wp_theme' );
	$summary = ( new SourceExporter() )->export( $staticberg_tmp . '/inactive' );
	staticberg_source_test_assert( 0 === $summary['templates'] && 1 === count( preg_grep( '/twentytwentyfour/', $summary['warnings'] ) ), 'A template of an inactive theme was not reported as left out.' );
	staticberg_source_test_wipe();
	staticberg_source_test_wipe();

	// Design source that cannot be imported fails before the site changes, naming the file.
	$design_failures = array(
		'missing_reference|.staticberg/templates.json'     => array( '.staticberg/templates.json' => staticberg_source_test_edit( $export_a, '.staticberg/templates.json', '"slug": "sidebar"', '"slug": "nowhere"' ) ),
		'missing_reference|.staticberg/templates/single.html' => array( '.staticberg/templates/single.html' => staticberg_source_test_edit( $export_a, '.staticberg/templates/single.html', 'pattern:callout', 'pattern:nope' ) ),
		'unsupported_feature|.staticberg/parts/header.html' => array( '.staticberg/parts/header.html' => staticberg_source_test_edit( $export_a, '.staticberg/parts/header.html', '"ref":"navigation:main-menu"', '"ref":7' ) ),
		'missing_reference|.staticberg/patterns.json'      => array( '.staticberg/patterns.json' => staticberg_source_test_edit( $export_a, '.staticberg/patterns.json', 'source-test.png', 'gone.png' ) ),
		'missing_reference|.staticberg/global-styles.json' => array( '.staticberg/global-styles.json' => staticberg_source_test_edit( $export_a, '.staticberg/global-styles.json', 'source-test.png', 'gone.png' ) ),
		'missing_reference|.staticberg/site.json'          => array( '.staticberg/site.json' => staticberg_source_test_edit( $export_a, '.staticberg/site.json', '/source-test.png"', '/gone.png"' ) ),
		'missing_reference|.staticberg/fonts.json'         => array( '.staticberg/fonts.json' => staticberg_source_test_edit( $export_a, '.staticberg/fonts.json', 'inter-400.woff2', 'gone.woff2' ) ),
		'missing_reference|global-styles.json'             => array( '.staticberg/global-styles.json' => staticberg_source_test_edit( $export_a, '.staticberg/global-styles.json', 'inter-400.woff2', 'gone.woff2' ) ),
		'invalid_file|.staticberg/fonts.json'              => array( '.staticberg/fonts.json' => staticberg_source_test_edit( $export_a, '.staticberg/fonts.json', '"public/design/fonts/lora-italic.ttf"', '"public/media/lora-italic.ttf"' ) ),
		'unsupported_file|public/design/fonts/run.exe'     => array( 'public/design/fonts/run.exe' => 'MZ' ),
		'unsupported_file|.staticberg/templates/nested/x.html' => array( '.staticberg/templates/nested/x.html' => 'x' ),
		'invalid_path|.staticberg/templates/Upper.html'    => array( '.staticberg/templates/Upper.html' => 'x' ),
	);
	foreach ( $design_failures as $expected => $changes ) {
		staticberg_source_test_variant( $export_a, $staticberg_tmp . '/design-' . md5( $expected ), $changes );
		$result = staticberg_source_test_import_code( $staticberg_tmp . '/design-' . md5( $expected ) );
		staticberg_source_test_assert( str_starts_with( $result, strtok( $expected, '|' ) . '|' ) && str_contains( $result, (string) strtok( '' ) ), 'Expected ' . $expected . ' but got: ' . $result );
	}
	staticberg_source_test_assert(
		array() === get_posts(
			array(
				'post_type'   => array( 'page', 'wp_template', 'wp_block' ),
				'numberposts' => -1,
			)
		),
		'A failed design import changed the site.'
	);

	// Existing design counts as content, so import refuses a site that has customized templates.
	staticberg_source_test_template( 'wp_template', 'index', '<!-- wp:post-content /-->' );
	$result = staticberg_source_test_import_code( $export_a );
	staticberg_source_test_assert( str_starts_with( $result, 'site_not_empty|' ) && str_contains( $result, 'wp_template "index"' ), 'A site with customized templates was not refused: ' . $result );
	staticberg_source_test_wipe();

	// A user who may not post unfiltered HTML must not import, because KSES would rewrite block markup.
	$editor = wp_insert_user(
		array(
			'user_login' => 'staticberg-source-editor',
			'user_pass'  => wp_generate_password(),
			'role'       => 'editor',
		)
	);
	$admin  = get_current_user_id();
	wp_set_current_user( $editor );
	$result = staticberg_source_test_import_code( $export_a );
	wp_set_current_user( $admin );
	wp_delete_user( $editor );
	staticberg_source_test_assert( str_starts_with( $result, 'forbidden|' ), 'A non-administrator import was not refused: ' . $result );

	// The committed golden fixture imports into an empty site and exports again without any difference.
	$fixture = dirname( __DIR__, 2 ) . '/fixtures/source';
	$result  = staticberg_source_test_import_code( $fixture );
	staticberg_source_test_assert( '' === $result, 'Importing the golden fixture failed: ' . $result );
	( new SourceExporter() )->export( $staticberg_tmp . '/fixture' );
	$expected = staticberg_source_test_hashes( $fixture );
	// The README documents the format and is not part of the source.
	unset( $expected['README.md'] );
	$actual  = staticberg_source_test_hashes( $staticberg_tmp . '/fixture' );
	$changed = array_keys( array_diff_assoc( $expected, $actual ) + array_diff_assoc( $actual, $expected ) );
	staticberg_source_test_assert( array() === $changed, 'Re-exporting the golden fixture changed: ' . implode( ', ', $changed ) );
	staticberg_source_test_wipe();

	// The address saved in Staticberg's settings travels with the source: export writes it, import saves it again, and a
	// source that gives none leaves a saved one alone. The golden fixture records one, so it round-trips unchanged above.
	$store = BuildStore::get_instance();
	$store->save_destination_url( 'https://kept.example/project/' );
	staticberg_source_test_variant(
		$fixture,
		$staticberg_tmp . '/unaddressed',
		array( '.staticberg/site.json' => staticberg_source_test_edit( $fixture, '.staticberg/site.json', ",\n    \"destination\": \"" . STATICBERG_SOURCE_TEST_ADDRESS . '"', '' ) )
	);
	$result = staticberg_source_test_import_code( $staticberg_tmp . '/unaddressed' );
	staticberg_source_test_assert( '' === $result, 'Importing a source without an address failed: ' . $result );
	staticberg_source_test_assert( 'https://kept.example/project/' === $store->destination_url(), 'A source without an address changed the saved one.' );
	( new SourceExporter() )->export( $staticberg_tmp . '/addressed' );
	staticberg_source_test_assert( 'https://kept.example/project/' === SiteSettingsDocument::parse_destination( SourceFilesystem::read_file( $staticberg_tmp . '/addressed/.staticberg/site.json' ) ), 'Export did not write the saved address.' );
	// An address given to the export is recorded in place of the saved one, which stays as it was.
	( new SourceExporter() )->export( $staticberg_tmp . '/overridden', null, 'https://override.example/site/' );
	staticberg_source_test_assert( 'https://override.example/site/' === SiteSettingsDocument::parse_destination( SourceFilesystem::read_file( $staticberg_tmp . '/overridden/.staticberg/site.json' ) ) && 'https://kept.example/project/' === $store->destination_url(), 'An address given to the export was not recorded, or changed the saved one.' );
	// With no address anywhere, or one no build could use, export refuses and writes nothing.
	delete_option( BuildStore::DESTINATION_OPTION );
	$result = staticberg_source_test_export_code( $staticberg_tmp . '/no-address' );
	staticberg_source_test_assert( str_starts_with( $result, 'destination_required|' ) && ! file_exists( $staticberg_tmp . '/no-address' ), 'Export without an address was not refused: ' . $result );
	$store->save_destination_url( 'ftp://kept.example/project/' );
	$result = staticberg_source_test_export_code( $staticberg_tmp . '/ftp-address' );
	staticberg_source_test_assert( str_starts_with( $result, 'invalid_destination|' ) && ! file_exists( $staticberg_tmp . '/ftp-address' ), 'Export with an unusable address was not refused: ' . $result );
	delete_option( BuildStore::DESTINATION_OPTION );
	staticberg_source_test_wipe();
	$result = staticberg_source_test_import_code( $staticberg_tmp . '/addressed' );
	staticberg_source_test_assert( '' === $result, 'Importing a source with an address failed: ' . $result );
	staticberg_source_test_assert( 'https://kept.example/project/' === $store->destination_url(), 'Import did not save the address the source gives.' );
	// What import would do to the saved address is told before it runs and after: the same address replaces nothing, another one is named. Checking needs an empty site, as import does.
	staticberg_source_test_wipe();
	$staticberg_preview = ( new SourceImporter() )->check( $staticberg_tmp . '/addressed' );
	staticberg_source_test_assert( 'https://kept.example/project/' === $staticberg_preview['destination'] && '' === $staticberg_preview['replaces'], 'An unchanged address was reported as replaced.' );
	$store->save_destination_url( 'https://other.example/' );
	$staticberg_preview = ( new SourceImporter() )->check( $staticberg_tmp . '/addressed' );
	staticberg_source_test_assert( 'https://other.example/' === $staticberg_preview['replaces'], 'The address an import would replace was not reported: ' . $staticberg_preview['replaces'] );
	staticberg_source_test_assert( 'https://other.example/' === $store->destination_url(), 'Checking a source changed the saved address.' );
	$importer = new SourceImporter();
	$importer->import( $staticberg_tmp . '/addressed', true );
	staticberg_source_test_assert( 'https://other.example/' === $importer->replaced_destination() && 'https://kept.example/project/' === $store->destination_url(), 'Import did not report the address it replaced.' );
	( new SourceExporter() )->export( $staticberg_tmp . '/addressed-again' );
	staticberg_source_test_assert( staticberg_source_test_hashes( $staticberg_tmp . '/addressed' ) === staticberg_source_test_hashes( $staticberg_tmp . '/addressed-again' ), 'Export, import, export changed a source that has an address.' );
	staticberg_source_test_wipe();
	// An address no build could use is refused before the site changes, naming the file.
	staticberg_source_test_variant(
		$staticberg_tmp . '/addressed',
		$staticberg_tmp . '/bad-address',
		array( '.staticberg/site.json' => staticberg_source_test_edit( $staticberg_tmp . '/addressed', '.staticberg/site.json', '"destination": "https://kept.example/project/"', '"destination": "ftp://kept.example/project/"' ) )
	);
	delete_option( BuildStore::DESTINATION_OPTION );
	$result = staticberg_source_test_import_code( $staticberg_tmp . '/bad-address' );
	staticberg_source_test_assert( str_starts_with( $result, 'invalid_file|' ) && str_contains( $result, '.staticberg/site.json' ), 'An unusable address was not refused: ' . $result );
	staticberg_source_test_assert( '' === $store->destination_url(), 'A refused source saved its address.' );
	staticberg_source_test_wipe();
	// The checks that follow export again, which needs an address.
	$store->save_destination_url( STATICBERG_SOURCE_TEST_ADDRESS );

	// Large and sideways photos: WordPress makes a `-scaled` or `-rotated` copy the main file but names sizes after the original.
	// At 3000x1900 the "large" height also rounds to 649 from the original and 648 from the scaled copy.
	$large    = staticberg_source_test_photo( 'large.jpg', 3000, 1900 );
	$sideways = staticberg_source_test_photo( 'sideways.jpg', 600, 400, 6 );
	$markup   = '';
	foreach ( array(
		$large    => 'large',
		$sideways => 'medium',
	) as $attachment_id => $size ) {
		$markup .= '<!-- wp:image {"id":' . $attachment_id . ',"sizeSlug":"' . $size . '"} --><figure class="wp-block-image size-' . $size . '"><img src="' . wp_get_attachment_image_url( $attachment_id, $size ) . '" alt="" class="wp-image-' . $attachment_id . '"/></figure><!-- /wp:image -->';
	}
	$markup .= '<!-- wp:paragraph --><p><a href="' . wp_get_original_image_url( $large ) . '">Original</a></p><!-- /wp:paragraph -->';
	staticberg_source_test_insert(
		array(
			'post_title'   => 'Photos',
			'post_name'    => 'photos',
			'post_content' => $markup,
		)
	);
	( new SourceExporter() )->export( $staticberg_tmp . '/photos' );
	$exported = SourceFilesystem::read_file( $staticberg_tmp . '/photos/content/posts/photos.html' );
	staticberg_source_test_assert( str_contains( $exported, '/large-scaled-1024x648.jpg"' ) && str_contains( $exported, '/sideways-rotated-200x300.jpg"' ), 'Resized photos were not renamed to what import generates: ' . $exported );
	staticberg_source_test_wipe();
	$result = staticberg_source_test_import_code( $staticberg_tmp . '/photos' );
	staticberg_source_test_assert( '' === $result, 'Importing resized photos failed: ' . $result );
	$uploads = wp_get_upload_dir();
	preg_match_all( '#' . preg_quote( $uploads['baseurl'], '#' ) . '/([^"]+)#', get_page_by_path( 'photos', OBJECT, 'post' )->post_content, $referenced );
	$broken = array_filter( $referenced[1], static fn( string $path ): bool => ! is_file( $uploads['basedir'] . '/' . $path ) );
	staticberg_source_test_assert( 3 === count( $referenced[1] ) && array() === $broken, 'Imported content points at missing images: ' . implode( ', ', $broken ) );
	( new SourceExporter() )->export( $staticberg_tmp . '/photos-again' );
	staticberg_source_test_assert( staticberg_source_test_hashes( $staticberg_tmp . '/photos' ) === staticberg_source_test_hashes( $staticberg_tmp . '/photos-again' ), 'Re-exporting resized photos changed the source.' );
	staticberg_source_test_wipe();

	WP_CLI::success( 'Source export/import integration checks passed.' );
} finally {
	SourceFilesystem::remove_tree( $staticberg_tmp );
	wp_delete_file( $staticberg_types_plugin );
	unregister_post_type( 'staticberg_book' );
	unregister_taxonomy( 'staticberg_genre' );
	flush_rewrite_rules( false );
}
