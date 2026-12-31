<?php
/**
 * Builds the Markdown documentation example end to end inside the disposable wp-env site.
 *
 * @package Staticberg\Tests
 */

use Staticberg\Source\DocsPostType;
use Staticberg\Source\SourceExporter;
use Staticberg\Source\SourceFilesystem;
use Staticberg\Source\SourceImporter;

require_once __DIR__ . '/helpers.php';

/**
 * Copies every file of one directory into another.
 *
 * @param string $from Existing directory.
 * @param string $to   Target directory, which may not already hold any of the files.
 */
function staticberg_docs_test_copy( string $from, string $to ): void {
	foreach ( SourceFilesystem::list_files( $from ) as $relative => $absolute ) {
		SourceFilesystem::copy_file( $absolute, $to . '/' . $relative );
	}
}

/**
 * Runs `wp staticberg ci-build` in its own process, as CI would.
 *
 * @param string $source Source directory.
 * @param string $output Output directory.
 * @return object{stdout: string, stderr: string, return_code: int} Process result.
 */
function staticberg_docs_test_build( string $source, string $output ): object {
	return WP_CLI::runcommand(
		'--user=admin staticberg ci-build --source=' . escapeshellarg( $source ) . ' --destination=https://example.org/project/ --output=' . escapeshellarg( $output ) . ' --yes',
		array(
			'launch'     => true,
			'return'     => 'all',
			'exit_error' => false,
		)
	);
}

/**
 * Finds the generated page of a Markdown file.
 *
 * @param string $file Source path of the Markdown file.
 * @return int Page ID, or zero.
 */
function staticberg_docs_test_page( string $file ): int {
	$ids = get_posts(
		array(
			'post_type'   => DocsPostType::NAME,
			'numberposts' => 1,
			'fields'      => 'ids',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Small test site.
			'meta_key'    => '_staticberg_markdown',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Small test site.
			'meta_value'  => $file,
		)
	);

	return $ids[0] ?? 0;
}

$fixture  = dirname( __DIR__, 2 ) . '/fixtures/docs-source';
$scratch  = trailingslashit( get_temp_dir() ) . 'staticberg-docs-' . bin2hex( random_bytes( 4 ) );
$failures = array();

try {
	// A repository of Markdown and images, with no Gutenberg content, builds and passes output validation.
	staticberg_source_test_wipe();
	$result = staticberg_docs_test_build( $fixture, $scratch . '/site' );
	staticberg_source_test_assert( 0 === $result->return_code, 'ci-build of the docs example must succeed: ' . $result->stderr . $result->stdout );
	$read_page = static fn( string $path ): string => SourceFilesystem::read_file( $scratch . '/site/' . $path );

	$home = $read_page( 'index.html' );
	foreach ( array( 'href="https://example.org/project/references/configuration/"', 'href="https://example.org/project/references/advanced/tuning/#memory-limits"', 'href="https://example.org/project/contributing/"' ) as $expected ) {
		staticberg_source_test_assert( str_contains( $home, $expected ), 'The landing page must link to ' . $expected );
	}
	preg_match( '#https://example\.org/project/(wp-content/uploads/staticberg-docs/public/images/diagram\.png)#', $home, $image );
	staticberg_source_test_assert( isset( $image[1] ) && is_file( $scratch . '/site/' . $image[1] ), 'The image in public/images must be published.' );
	staticberg_source_test_assert( is_file( $scratch . '/site/wp-content/uploads/staticberg-docs/references/advanced/screenshot.png' ), 'An image beside a document must be published.' );
	staticberg_source_test_assert( 1 === substr_count( $home, '<h1' ), 'A heading that repeats the title must not be shown twice.' );
	// A site without posts must still publish its sitemap, which WordPress serves as "404" by default.
	staticberg_source_test_assert( str_contains( $read_page( 'wp-sitemap.xml' ), 'wp-sitemap-posts-staticberg_doc-1.xml' ), 'The sitemap index must be published.' );
	staticberg_source_test_assert( str_contains( $read_page( 'wp-sitemap-posts-staticberg_doc-1.xml' ), 'https://example.org/project/references/configuration/' ), 'The sitemap must list the documentation pages.' );
	// Twenty Twenty-Five's header names no menu, so it shows the generated one. References is listed first, against the alphabet.
	staticberg_source_test_assert( preg_match( '#<nav.*?</nav>#s', $home, $navigation ) && strpos( $navigation[0], '>References<' ) < strpos( $navigation[0], '>Contributing<' ), 'Navigation must follow the section order.' );
	staticberg_source_test_assert( str_contains( $navigation[0], '>Tuning<' ) && ! str_contains( $navigation[0], 'Performance tuning' ), 'The menu must use navLabel.' );
	staticberg_source_test_assert( ! str_contains( $navigation[0], 'Releasing' ), 'A hidden page must not be in the menu.' );
	staticberg_source_test_assert( str_contains( $read_page( 'contributing/releasing/index.html' ), 'leaves it out' ), 'A hidden page must still be published.' );

	$code = $read_page( 'references/configuration/index.html' );
	staticberg_source_test_assert( str_contains( $code, '<table>' ), 'Tables must be rendered.' );
	staticberg_source_test_assert( ! str_contains( $code, '<iframe' ) && ! str_contains( $code, 'wp-embedded-content' ), 'A URL in a code block must not become an embed.' );
	staticberg_source_test_assert( str_contains( html_entity_decode( wp_strip_all_tags( $code ) ), "[section]\nurl=https://example.com/\nhttps://example.com/on-its-own-line" ), 'Code blocks must keep their text.' );
	staticberg_source_test_assert( ! str_contains( $code, 'Tools may leave comments' ), 'Markdown comments must not be published.' );
	staticberg_source_test_assert( str_contains( $read_page( 'contributing/development/index.html' ), 'Run the checks' ), 'Nested pages must be published.' );

	// The imported pages are read-only and labelled; ordinary pages are not affected.
	staticberg_source_test_wipe();
	( new SourceImporter() )->import( $fixture, true );
	$generated = staticberg_docs_test_page( 'references/configuration.md' );
	$ordinary  = staticberg_source_test_insert(
		array(
			'post_type'  => 'page',
			'post_title' => 'Extra',
		)
	);
	staticberg_source_test_assert( $generated > 0, 'The generated page must record its file.' );
	// Section order: the fixture lists References before Contributing, against the alphabetical order.
	staticberg_source_test_assert( get_post( staticberg_docs_test_page( 'references/index.md' ) )->menu_order < get_post( staticberg_docs_test_page( 'contributing/index.md' ) )->menu_order, 'Sections must be ordered.' );
	staticberg_source_test_assert( ! current_user_can( 'edit_post', $generated ) && ! current_user_can( 'delete_post', $generated ), 'A generated page must not be editable or deletable.' );
	staticberg_source_test_assert( current_user_can( 'edit_post', $ordinary ), 'Other pages must stay editable.' );
	$states = apply_filters( 'display_post_states', array(), get_post( $generated ) );
	staticberg_source_test_assert( str_contains( implode( ' ', $states ), 'references/configuration.md' ), 'The admin list must name the Markdown file.' );

	// Export keeps the configuration and ordinary content, never the generated pages.
	$summary = ( new SourceExporter() )->export( $scratch . '/export' );
	staticberg_source_test_assert( 1 === $summary['pages'], 'Only the ordinary page must be exported.' );
	staticberg_source_test_assert( is_file( $scratch . '/export/content/pages/extra.html' ), 'The ordinary page must be exported.' );
	staticberg_source_test_assert( ! is_dir( $scratch . '/export/content/pages/references' ) && ! is_file( $scratch . '/export/content/pages/references.html' ), 'Generated pages must not be exported.' );
	staticberg_source_test_assert( str_contains( SourceFilesystem::read_file( $scratch . '/export/.staticberg/site.json' ), '"directory": "contributing"' ), 'The sections must be kept in site.json.' );
	staticberg_source_test_assert( str_contains( implode( ' ', $summary['warnings'] ), 'references, contributing' ), 'Export must say that the folders are not included.' );

	// The snapshot alone is refused, and with the repository's folders it imports again.
	staticberg_source_test_wipe();
	$code = staticberg_source_test_import_code( $scratch . '/export' );
	staticberg_source_test_assert( str_starts_with( $code, 'missing_reference|references' ), 'A snapshot without its Markdown folders must be refused: ' . $code );
	foreach ( array( 'references', 'contributing', 'public/images' ) as $folder ) {
		staticberg_docs_test_copy( $fixture . '/' . $folder, $scratch . '/export/' . $folder );
	}
	$code = staticberg_source_test_import_code( $scratch . '/export' );
	staticberg_source_test_assert( '' === $code, 'The merged repository must import: ' . $code );

	// A customized template that picks the generated menu survives the round trip by its slug.
	$docs_menu = get_page_by_path( 'staticberg-docs', OBJECT, 'wp_navigation' );
	staticberg_source_test_assert( null !== $docs_menu && ! current_user_can( 'edit_post', $docs_menu->ID ) && ! current_user_can( 'delete_post', $docs_menu->ID ), 'The generated menu must be read-only.' );
	$part = staticberg_source_test_insert(
		array(
			'post_type'    => 'wp_template_part',
			'post_title'   => 'Header',
			'post_name'    => 'header',
			'post_content' => '<!-- wp:navigation {"ref":' . $docs_menu->ID . '} /-->',
		)
	);
	wp_set_object_terms( $part, get_stylesheet(), 'wp_theme' );
	$summary = ( new SourceExporter() )->export( $scratch . '/menu' );
	staticberg_source_test_assert( 0 === $summary['menus'] && ! is_file( $scratch . '/menu/.staticberg/navigation.json' ), 'The generated menu must not be exported.' );
	staticberg_source_test_assert( str_contains( SourceFilesystem::read_file( $scratch . '/menu/.staticberg/parts/header.html' ), '"ref":"navigation:staticberg-docs"' ), 'A reference to the generated menu must be portable.' );
	foreach ( array( 'references', 'contributing', 'public/images' ) as $folder ) {
		staticberg_docs_test_copy( $fixture . '/' . $folder, $scratch . '/menu/' . $folder );
	}
	staticberg_source_test_wipe();
	$code = staticberg_source_test_import_code( $scratch . '/menu' );
	staticberg_source_test_assert( '' === $code, 'A reference to the generated menu must import: ' . $code );
	$docs_menu = get_page_by_path( 'staticberg-docs', OBJECT, 'wp_navigation' );
	$part      = get_page_by_path( 'header', OBJECT, 'wp_template_part' );
	staticberg_source_test_assert( str_contains( $part->post_content, '"ref":' . $docs_menu->ID . '}' ), 'The reference must point at the new menu.' );

	// A page someone adds at a section's address cannot be exported, because it could never be imported.
	$stray = staticberg_source_test_insert(
		array(
			'post_type'  => 'page',
			'post_title' => 'References',
			'post_name'  => 'references',
		)
	);
	$code  = staticberg_source_test_export_code( $scratch . '/stray' );
	staticberg_source_test_assert( str_starts_with( $code, 'path_collision|' ) && str_contains( $code, 'content/pages/references.html' ), 'A page inside a section must stop the export: ' . $code );
	wp_delete_post( $stray, true );

	// A site with its own pages and posts keeps documentation apart from them.
	staticberg_source_test_wipe();
	( new SourceImporter() )->import( $fixture, true );
	$doc     = staticberg_docs_test_page( 'references/configuration.md' );
	$home_id = staticberg_source_test_insert(
		array(
			'post_type'    => 'page',
			'post_title'   => 'Home',
			'post_content' => '<!-- wp:page-list /--><!-- wp:navigation-link {"label":"Settings","type":"staticberg_doc","id":' . $doc . ',"url":"' . get_permalink( $doc ) . '","kind":"post-type"} /-->',
		)
	);
	staticberg_source_test_insert(
		array(
			'post_type'    => 'post',
			'post_title'   => 'Release notes',
			'post_content' => '<!-- wp:paragraph --><p>News.</p><!-- /wp:paragraph -->',
		)
	);
	update_option( 'show_on_front', 'page' );
	update_option( 'page_on_front', $home_id );
	$summary = ( new SourceExporter() )->export( $scratch . '/mixed' );
	staticberg_source_test_assert( 1 === $summary['pages'] && 1 === $summary['posts'], 'Only the ordinary page and post must be exported.' );
	staticberg_source_test_assert( ! str_contains( implode( ' ', $summary['warnings'] ), DocsPostType::NAME ), 'The documentation post type must not be reported as unsupported.' );
	staticberg_source_test_assert( str_contains( SourceFilesystem::read_file( $scratch . '/mixed/content/pages/home.html' ), '"id":"page:references/configuration"' ), 'A menu link to a documentation page must be portable.' );
	foreach ( array( 'references', 'contributing', 'public/images' ) as $folder ) {
		staticberg_docs_test_copy( $fixture . '/' . $folder, $scratch . '/mixed/' . $folder );
	}
	// Posts get their own template: the default theme's links to author archives, which a static site lacks.
	SourceFilesystem::write_file( $scratch . '/mixed/.staticberg/templates/single.html', '<!-- wp:paragraph --><p>Post template</p><!-- /wp:paragraph --><!-- wp:post-content /-->' );
	SourceFilesystem::write_file( $scratch . '/mixed/.staticberg/templates.json', '{"formatVersion":1,"templates":[{"slug":"single","title":"Single post"}]}' );
	staticberg_source_test_wipe();
	$result = staticberg_docs_test_build( $scratch . '/mixed', $scratch . '/mixed-site' );
	staticberg_source_test_assert( 0 === $result->return_code, 'ci-build of a mixed site must succeed: ' . $result->stderr . $result->stdout );
	$read_mixed = static fn( string $path ): string => SourceFilesystem::read_file( $scratch . '/mixed-site/' . $path );
	$front      = $read_mixed( 'index.html' );
	staticberg_source_test_assert( 1 === preg_match( '#<ul class="wp-block-page-list">.*?</ul>#s', $front, $page_list ) && str_contains( $page_list[0], '>Home<' ) && ! str_contains( $page_list[0], '>Configuration<' ), 'Page lists must not show documentation.' );
	staticberg_source_test_assert( str_contains( $front, 'href="https://example.org/project/references/configuration/"' ), 'A menu link to a documentation page must resolve.' );
	staticberg_source_test_assert( str_contains( $read_mixed( 'release-notes/index.html' ), 'News.' ), 'Posts must be published.' );
	staticberg_source_test_assert( str_contains( $read_mixed( 'release-notes/index.html' ), 'Post template' ), 'Posts must use the post template.' );
	$configuration = $read_mixed( 'references/configuration/index.html' );
	staticberg_source_test_assert( str_contains( $configuration, '<table>' ) && ! str_contains( $configuration, 'Post template' ), 'Documentation must not use the post template.' );
	staticberg_source_test_assert( ! str_contains( $read_mixed( 'feed/index.html' ), '/references/' ), 'The feed must list posts only.' );

	// A theme or a customized template named for the post type replaces the page template, also on the front page.
	staticberg_source_test_wipe();
	staticberg_docs_test_copy( $fixture, $scratch . '/templated' );
	SourceFilesystem::write_file( $scratch . '/templated/.staticberg/templates/single-staticberg_doc.html', '<!-- wp:paragraph --><p>Docs template</p><!-- /wp:paragraph --><!-- wp:post-content /-->' );
	SourceFilesystem::write_file( $scratch . '/templated/.staticberg/templates.json', '{"formatVersion":1,"templates":[{"slug":"single-staticberg_doc","title":"Documentation page"}]}' );
	$result = staticberg_docs_test_build( $scratch . '/templated', $scratch . '/templated-site' );
	staticberg_source_test_assert( 0 === $result->return_code, 'A documentation template must build: ' . $result->stderr . $result->stdout );
	foreach ( array( 'index.html', 'references/configuration/index.html' ) as $templated ) {
		staticberg_source_test_assert( str_contains( SourceFilesystem::read_file( $scratch . '/templated-site/' . $templated ), 'Docs template' ), 'The documentation template must be used on ' . $templated );
	}

	// Without pretty permalinks WordPress addresses documentation by query, which the build still maps to folders.
	staticberg_source_test_wipe();
	staticberg_docs_test_copy( $fixture, $scratch . '/plain' );
	$settings = json_decode( SourceFilesystem::read_file( $fixture . '/.staticberg/site.json' ), true );

	$settings['site']['permalinks']['structure'] = '';
	SourceFilesystem::write_file( $scratch . '/plain/.staticberg/site.json', (string) wp_json_encode( $settings ) );
	$result = staticberg_docs_test_build( $scratch . '/plain', $scratch . '/plain-site' );
	staticberg_source_test_assert( 0 === $result->return_code, 'Docs without pretty permalinks must build: ' . $result->stderr . $result->stdout );
	staticberg_source_test_assert( str_contains( SourceFilesystem::read_file( $scratch . '/plain-site/index.html' ), 'href="https://example.org/project/references/configuration/"' ) && is_file( $scratch . '/plain-site/references/configuration/index.html' ), 'Query addresses must become folder addresses.' );

	// Markdown becomes blocks the theme styles, also inside lists, and HTML links resolve like Markdown ones.
	staticberg_source_test_wipe();
	staticberg_docs_test_copy( $fixture, $scratch . '/blocks-source' );
	$markdown = "---\ntitle: Blocks\n---\n"
		. "1. Run:\n   ```bash\n   wp staticberg ci-build\n   ```\n2. Done\n\n"
		. "- [x] Ticked\n\n"
		. "![Alone](../public/images/diagram.png)\n\n"
		. "<details>\n<summary>More</summary>\n\n<a href=\"configuration.md\">Settings</a> <img src=\"advanced/screenshot.png\" alt=\"Shot\">\n\n</details>\n\n"
		. "<div>\nhttps://www.youtube.com/watch?v=dQw4w9WgXcQ\n</div>\n\n"
		. "<script>alert(1)</script>\n\n"
		. "> [!WARNING]\n> Careful.\n";
	file_put_contents( $scratch . '/blocks-source/references/blocks.md', $markdown ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable test source.
	$result = staticberg_docs_test_build( $scratch . '/blocks-source', $scratch . '/blocks' );
	staticberg_source_test_assert( 0 === $result->return_code, 'Markdown with HTML must build: ' . $result->stderr . $result->stdout );
	$blocks_page = SourceFilesystem::read_file( $scratch . '/blocks/references/blocks/index.html' );
	// WordPress loads a block's styles only when the block is on the page, here inside a list item.
	staticberg_source_test_assert( str_contains( $blocks_page, '.wp-block-code{' ) || str_contains( $blocks_page, '.wp-block-code {' ), 'The styles of the code block must be loaded.' );
	staticberg_source_test_assert( 1 === preg_match( '#<pre[^>]* class="wp-block-code[^"]* language-bash[^"]*"[^>]*><code>#', $blocks_page ), 'Code in a list must be a code block.' );
	staticberg_source_test_assert( str_contains( $blocks_page, '<figure class="wp-block-image' ), 'An image on its own must be an image block.' );
	staticberg_source_test_assert( str_contains( $blocks_page, 'type="checkbox"' ), 'Task lists must keep their checkboxes.' );
	staticberg_source_test_assert( str_contains( $blocks_page, '<li class="task-list-item">' ) && str_contains( $blocks_page, '.task-list-item{list-style-type:none}' ), 'A task must show its checkbox instead of a bullet.' );
	staticberg_source_test_assert( str_contains( $blocks_page, '<a href="https://example.org/project/references/configuration/">Settings</a>' ), 'A link written as HTML must resolve.' );
	staticberg_source_test_assert( str_contains( $blocks_page, 'src="https://example.org/project/wp-content/uploads/staticberg-docs/references/advanced/screenshot.png"' ), 'An image written as HTML must resolve.' );
	staticberg_source_test_assert( ! str_contains( $blocks_page, '<iframe' ), 'A URL alone on a line of HTML must not become an embed.' );
	staticberg_source_test_assert( ! str_contains( $blocks_page, '<script>alert(1)' ) && str_contains( $blocks_page, '&lt;script' ), 'Script tags must show as text.' );

	staticberg_source_test_assert( str_contains( $blocks_page, 'markdown-alert-warning' ) && str_contains( $blocks_page, '<strong>Warning</strong>' ), 'An alert must be a titled group.' );
	staticberg_source_test_assert( str_contains( $blocks_page, '--wp--custom--staticberg--alert--warning,' ), 'The alert colors must be on a page with an alert.' );
	staticberg_source_test_assert( ! str_contains( SourceFilesystem::read_file( $scratch . '/blocks/index.html' ), '--staticberg-alert' ), 'A page without an alert must not carry the alert colors.' );

	// A code block with a language is highlighted and offers to copy, and only such a page loads the script.
	staticberg_source_test_assert( str_contains( $blocks_page, 'class="wp-block-code language-bash staticberg-code"' ) && str_contains( $blocks_page, 'data-copy="Copy"' ), 'A code block with a language must be marked for copying.' );
	staticberg_source_test_assert( str_contains( $read_page( 'references/configuration/index.html' ), '<span class="hl-' ), 'Code must be highlighted.' );
	staticberg_source_test_assert( str_contains( $blocks_page, '--wp--custom--staticberg--code--keyword' ) && str_contains( $blocks_page, 'src/frontend/code.js' ), 'The code styles and script must be on a page with code.' );
	staticberg_source_test_assert( is_file( $scratch . '/blocks/wp-content/plugins/staticberg/src/frontend/code.js' ), 'The copy script must be published.' );
	staticberg_source_test_assert( ! str_contains( SourceFilesystem::read_file( $scratch . '/blocks/index.html' ), 'src/frontend/code.js' ), 'A page without code must not load the script.' );

	staticberg_source_test_assert( str_contains( $blocks_page, ':where(.markdown-alert .markdown-alert-title)::before {' ), 'An alert must have an icon that a theme can easily replace.' );
	// A browser draws nothing for an SVG that does not parse, so the icons of the WordPress under test are parsed here.
	preg_match_all( '#--staticberg-alert-icon:url\("data:image/svg\+xml,([^"]+)"\)#', $blocks_page, $icons );
	$parsed_before = libxml_use_internal_errors( true );
	$valid_icons   = array_filter( $icons[1], static fn( string $icon ): bool => false !== simplexml_load_string( rawurldecode( $icon ) ) );
	libxml_clear_errors();
	libxml_use_internal_errors( $parsed_before );
	staticberg_source_test_assert( 5 === count( $valid_icons ), 'Each kind of alert must have an icon that is a valid SVG.' );

	// The properties the alert styles read are the ones WordPress makes from a theme's `theme.json`.
	$set_alert_color = static fn( $data ) => $data->update_with(
		array(
			'version'  => 3,
			'settings' => array( 'custom' => array( 'staticberg' => array( 'alert' => array( 'warning' => '#123456' ) ) ) ),
		)
	);
	add_filter( 'wp_theme_json_data_theme', $set_alert_color );
	wp_clean_theme_json_cache();
	staticberg_source_test_assert( str_contains( wp_get_global_stylesheet( array( 'variables' ) ), '--wp--custom--staticberg--alert--warning: #123456;' ), 'A theme must be able to set an alert color.' );
	remove_filter( 'wp_theme_json_data_theme', $set_alert_color );
	wp_clean_theme_json_cache();

	// A broken link written as HTML fails like a Markdown one.
	staticberg_source_test_wipe();
	file_put_contents( $scratch . '/blocks-source/references/blocks.md', "---\ntitle: Blocks\n---\n<a href=\"missing.md\">Gone</a>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable test source.
	$result = staticberg_docs_test_build( $scratch . '/blocks-source', $scratch . '/missing' );
	staticberg_source_test_assert( 0 !== $result->return_code && str_contains( $result->stderr . $result->stdout, 'missing.md' ), 'A broken HTML link must fail the build: ' . $result->stderr . $result->stdout );

	// A broken Markdown link fails before anything is imported or written.
	staticberg_source_test_wipe();
	staticberg_docs_test_copy( $fixture, $scratch . '/broken-source' );
	SourceFilesystem::remove_tree( $scratch . '/broken-source/references/advanced/tuning.md' );
	$result = staticberg_docs_test_build( $scratch . '/broken-source', $scratch . '/broken' );
	staticberg_source_test_assert( 0 !== $result->return_code, 'A broken Markdown link must fail the build.' );
	staticberg_source_test_assert( str_contains( $result->stderr . $result->stdout, 'tuning.md' ), 'The failure must name the link: ' . $result->stderr . $result->stdout );
	staticberg_source_test_assert( ! file_exists( $scratch . '/broken' ), 'A source that cannot be read must not leave output.' );

	// A theme that follows the contract gives documentation its own template with a sidebar.
	staticberg_source_test_wipe();
	staticberg_docs_test_copy( $fixture, $scratch . '/themed' );
	staticberg_docs_test_copy( dirname( __DIR__ ) . '/fixtures/docs-theme', $scratch . '/themed/themes/staticberg-docs-test' );
	$settings          = json_decode( SourceFilesystem::read_file( $fixture . '/.staticberg/site.json' ), true );
	$settings['theme'] = array(
		'source' => 'local',
		'slug'   => 'staticberg-docs-test',
	);
	SourceFilesystem::write_file( $scratch . '/themed/.staticberg/site.json', (string) wp_json_encode( $settings ) );
	$result = staticberg_docs_test_build( $scratch . '/themed', $scratch . '/themed-site' );
	staticberg_source_test_assert( 0 === $result->return_code, 'ci-build with the documentation theme must succeed: ' . $result->stderr . $result->stdout );
	$tuning = SourceFilesystem::read_file( $scratch . '/themed-site/references/advanced/tuning/index.html' );
	staticberg_source_test_assert( str_contains( $tuning, 'docs-sidebar' ), 'Documentation pages must use the documentation template.' );
	staticberg_source_test_assert( str_contains( SourceFilesystem::read_file( $scratch . '/themed-site/index.html' ), 'docs-sidebar' ), 'A documentation front page must use it too.' );
	staticberg_source_test_assert( 1 === preg_match( '#<a class="wp-block-navigation-item__content"[^>]*aria-current="page"[^>]*><span class="wp-block-navigation-item__label">Tuning<#', $tuning ), 'The current page must be marked.' );
	staticberg_source_test_assert( 1 === substr_count( $tuning, 'aria-current="page"' ), 'Only the current page may be marked.' );
	staticberg_source_test_assert( str_contains( $tuning, 'current-menu-ancestor' ) && str_contains( $tuning, 'open-always' ), 'Parents must be marked and shown open.' );

	// The editor asks for the same highlighting; code is taken as written, entities included.
	$request = new WP_REST_Request( 'POST', '/staticberg/v1/highlight' );
	$request->set_param( 'code', 'const a = "<b> &amp;";' );
	$request->set_param( 'language', 'js' );
	$answer = rest_do_request( $request );
	staticberg_source_test_assert( 200 === $answer->get_status() && str_contains( (string) $answer->get_data()['html'], '<span class="hl-keyword">const</span>' ), 'The editor must get highlighted code.' );
	staticberg_source_test_assert( str_contains( (string) $answer->get_data()['html'], '&lt;b&gt; &amp;amp;' ), 'Highlighted code must stay as written.' );
} catch ( Throwable $failure ) {
	$failures[] = $failure->getMessage();
} finally {
	// The documentation theme was installed by a build above; the other tests expect the default theme.
	// The builds ran in other processes, so the cached active theme is stale and the switch would be skipped.
	wp_cache_flush();
	switch_theme( 'twentytwentyfive' );
	SourceFilesystem::remove_tree( get_theme_root() . '/staticberg-docs-test' );
	SourceFilesystem::remove_tree( $scratch );
	staticberg_source_test_wipe();
}

if ( array() !== $failures ) {
	WP_CLI::error( 'Markdown documentation integration failed: ' . implode( ' | ', $failures ) );
}
WP_CLI::success( 'Markdown documentation integration passed.' );
