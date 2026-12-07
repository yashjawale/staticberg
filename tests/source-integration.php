<?php
/**
 * Runs the source export/import round trip inside the disposable wp-env site.
 *
 * Run on a freshly installed site with `npm run test:source`, which enables pretty permalinks and runs as an administrator.
 * The script deletes all posts, pages, attachments, categories, and tags it finds.
 *
 * @package Staticberg\Tests
 */

use Staticberg\BuildService;
use Staticberg\Source\SourceException;
use Staticberg\Source\SourceExporter;
use Staticberg\Source\SourceFilesystem;
use Staticberg\Source\SourceImporter;

/**
 * Asserts one integration condition.
 *
 * @param bool   $condition Whether the assertion passed.
 * @param string $message   Failure details.
 * @throws RuntimeException When the assertion fails.
 */
function staticberg_source_test_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( esc_html( $message ) );
	}
}

/**
 * Deletes every post, attachment, category, and tag so the site counts as empty.
 */
function staticberg_source_test_wipe(): void {
	$posts = get_posts(
		array(
			'post_type'   => 'any',
			'post_status' => 'any',
			'numberposts' => -1,
			'fields'      => 'ids',
		)
	);
	foreach ( $posts as $post_id ) {
		wp_delete_post( $post_id, true );
	}
	staticberg_source_test_wipe_navigation();
	foreach ( get_terms(
		array(
			'taxonomy'   => array( 'category', 'post_tag' ),
			'hide_empty' => false,
		)
	) as $term ) {
		if ( (int) get_option( 'default_category' ) !== $term->term_id ) {
			wp_delete_term( $term->term_id, $term->taxonomy );
		}
	}
	update_option( 'show_on_front', 'posts' );
	update_option( 'page_on_front', 0 );
	update_option( 'page_for_posts', 0 );
}

/**
 * Deletes navigation posts that WordPress creates as a side effect of rendering.
 */
function staticberg_source_test_wipe_navigation(): void {
	foreach ( get_posts(
		array(
			'post_type'   => 'wp_navigation',
			'post_status' => 'any',
			'numberposts' => -1,
			'fields'      => 'ids',
		)
	) as $post_id ) {
		wp_delete_post( $post_id, true );
	}
}

/**
 * Creates a published post-like record and returns its ID.
 *
 * @param array<string, mixed> $args Arguments for wp_insert_post(); the status defaults to publish.
 * @return int New post ID.
 * @throws RuntimeException When WordPress rejects the record.
 */
function staticberg_source_test_insert( array $args ): int {
	$post_id = wp_insert_post( wp_slash( array_merge( array( 'post_status' => 'publish' ), $args ) ), true );
	if ( is_wp_error( $post_id ) ) {
		throw new RuntimeException( esc_html( $post_id->get_error_message() ) );
	}

	return $post_id;
}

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
 * Seeds "site A": nested same-slug pages, terms, media, awkward block markup, and content that must never be exported.
 */
function staticberg_source_test_seed(): void {
	require_once ABSPATH . 'wp-admin/includes/image.php';

	update_option( 'blogname', 'Source "A" \\ site' );
	// Taxonomy and post type rewrites are registered at `init`, so pretty permalinks must be on before this process starts.
	staticberg_source_test_assert( '/%postname%/' === get_option( 'permalink_structure' ), 'Run `npm run test:source`, which enables /%postname%/ permalinks first.' );

	$uploads = wp_upload_dir();
	$file    = $uploads['path'] . '/source-test.png';
	SourceFilesystem::copy_file( dirname( __DIR__ ) . '/fixtures/source/public/media/2026/10/photo.png', $file );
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
	wp_insert_term( 'PHP', 'post_tag', array( 'slug' => 'php' ) );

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
			'post_title'    => 'Secret password',
			'post_name'     => 'secret-password',
			'post_password' => 'hunter2',
		)
	);
}

/**
 * Maps every file under a directory to its content hash.
 *
 * @param string $directory Source directory.
 * @return array<string, string> Relative path => SHA-256 digest.
 */
function staticberg_source_test_hashes( string $directory ): array {
	$hashes = array();
	foreach ( SourceFilesystem::list_files( $directory ) as $relative => $absolute ) {
		$hashes[ $relative ] = hash( 'sha256', SourceFilesystem::read_file( $absolute ) );
	}

	return $hashes;
}

/**
 * Builds the static site and returns its pages with database IDs normalized away.
 *
 * @param string $output Build directory, which must not exist.
 * @return array<string, string> Relative path => normalized content.
 */
function staticberg_source_test_build( string $output ): array {
	BuildService::get_instance()->build( 'https://example.test/', $output );
	$hashes = array();
	foreach ( SourceFilesystem::list_files( $output ) as $relative => $absolute ) {
		$contents = SourceFilesystem::read_file( $absolute );
		if ( preg_match( '/\.(html|xml|json|txt)$/', $relative ) ) {
			// IDs and publish times legitimately differ between the two sites; everything else must match.
			$contents = (string) preg_replace( '#(wp-image-|postid-|page-id-|parent-pageid-|attachment-|post-|page-|category-|tag-|term-|\?p=|\?page_id=|"id":|/wp/v2/\w+/|name="comment_post_ID" value=")\d+#', '$1N', $contents );
			$contents = (string) preg_replace( '#<(pubDate|lastBuildDate|updated|lastmod)>[^<]*</\1>#', '<$1>T</$1>', $contents );
			if ( preg_match_all( '#<url>.*?</url>#', $contents, $urls ) ) {
				// Sitemaps list entries in database ID order, which differs between the sites.
				sort( $urls[0] );
				$contents = implode( '', $urls[0] );
			}
		}
		$hashes[ $relative ] = $contents;
	}

	return $hashes;
}

/**
 * Describes the first differing line of two documents.
 *
 * @param string $left  First document.
 * @param string $right Second document.
 * @return string Short description for a failure message.
 */
function staticberg_source_test_first_difference( string $left, string $right ): string {
	$left_lines  = explode( "\n", $left );
	$right_lines = explode( "\n", $right );
	foreach ( $left_lines as $index => $line ) {
		if ( ( $right_lines[ $index ] ?? null ) !== $line ) {
			return 'A: ' . substr( $line, 0, 300 ) . ' | B: ' . substr( $right_lines[ $index ] ?? '', 0, 300 );
		}
	}

	return 'B has extra lines';
}

/**
 * Runs an import and returns the failure code, or '' on success.
 *
 * @param string $source         Source directory or ZIP.
 * @param bool   $confirm_sample Whether deleting WordPress's sample content is confirmed.
 * @return string Error code and message joined by `|`.
 */
function staticberg_source_test_import_code( string $source, bool $confirm_sample = true ): string {
	try {
		( new SourceImporter() )->import( $source, $confirm_sample );
	} catch ( SourceException $exception ) {
		return $exception->get_error_code() . '|' . $exception->getMessage();
	}

	return '';
}

$staticberg_tmp = trailingslashit( get_temp_dir() ) . 'staticberg-source-test-' . bin2hex( random_bytes( 6 ) );
SourceFilesystem::make_directory( $staticberg_tmp );

try {
	staticberg_source_test_assert( current_user_can( 'unfiltered_html' ), 'Run this test as an administrator (--user=admin).' );
	staticberg_source_test_wipe();
	staticberg_source_test_seed();

	// Site A: export, check what was left out, and build.
	$build_a = staticberg_source_test_build( $staticberg_tmp . '/build-a' );
	// Rendering the theme header created WordPress's automatic navigation menu, which must not block export.
	staticberg_source_test_assert( array() !== get_posts( array( 'post_type' => 'wp_navigation' ) ), 'Building did not create the automatic navigation menu.' );
	staticberg_source_test_seed_private();
	$export_a = $staticberg_tmp . '/a';
	( new SourceExporter() )->export( $export_a );
	$files_a = staticberg_source_test_hashes( $export_a );
	staticberg_source_test_assert( array() === array_filter( array_keys( $files_a ), static fn( string $path ): bool => str_contains( $path, 'secret' ) ), 'Draft, private, scheduled, or password-protected content was exported.' );
	staticberg_source_test_assert( isset( $files_a['content/pages/docs/install.html'], $files_a['content/pages/guides/install.html'] ), 'Same-slug pages under different parents did not both export.' );
	$old_page_id = get_page_by_path( 'docs/install' )->ID;

	// Site B: import into an empty site; IDs are new, and the source and the built site must be equivalent.
	staticberg_source_test_wipe();
	// Viewing a new site creates the same menu, which must not make the site count as having content.
	WP_Navigation_Fallback::get_fallback();
	$result = staticberg_source_test_import_code( $export_a );
	staticberg_source_test_assert( '' === $result, 'Importing into an empty site failed: ' . $result );
	staticberg_source_test_assert( get_page_by_path( 'docs/install' )->ID !== $old_page_id, 'Imported records unexpectedly kept their old IDs.' );
	staticberg_source_test_assert( wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ) === 'Source "A" \\ site', 'The site title with quotes and a backslash did not survive.' );
	$export_b = $staticberg_tmp . '/b';
	( new SourceExporter() )->export( $export_b );
	staticberg_source_test_assert( staticberg_source_test_hashes( $export_b ) === $files_a, 'Export, import, export did not reproduce the same source.' );
	$build_b = staticberg_source_test_build( $staticberg_tmp . '/build-b' );
	staticberg_source_test_assert( array_keys( $build_a ) === array_keys( $build_b ), 'The built sites contain different files.' );
	$different = array_keys( array_diff_assoc( $build_a, $build_b ) );
	staticberg_source_test_assert( array() === $different, 'The built sites differ in: ' . implode( ', ', $different ) . '. ' . implode( ' ## ', array_map( static fn( string $file ): string => $file . ' -> ' . staticberg_source_test_first_difference( $build_a[ $file ], $build_b[ $file ] ), array_slice( $different, 0, 4 ) ) ) );

	// ZIP round trip.
	$zip = $staticberg_tmp . '/source.zip';
	( new SourceExporter() )->export( $zip );
	staticberg_source_test_wipe();
	$result = staticberg_source_test_import_code( $zip );
	staticberg_source_test_assert( '' === $result, 'Importing a ZIP failed: ' . $result );
	( new SourceExporter() )->export( $staticberg_tmp . '/c' );
	staticberg_source_test_assert( staticberg_source_test_hashes( $staticberg_tmp . '/c' ) === $files_a, 'The ZIP round trip changed the source.' );

	// Authoring URLs never reach source: importing under a different site URL gives the same source and no stale URLs.
	$authoring_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	staticberg_source_test_assert( ! str_contains( SourceFilesystem::read_file( $export_a . '/content/posts/hello-source.html' ), $authoring_host ), 'The authoring URL leaked into exported content.' );
	$other_url = static fn(): string => 'https://other.example';
	staticberg_source_test_wipe();
	// The uploads URL derives from the WP_CONTENT_URL constant, so move it to the other host explicitly.
	$other_uploads = static function ( array $dirs ): array {
		foreach ( array( 'url', 'baseurl' ) as $key ) {
			$dirs[ $key ] = preg_replace( '#^https?://[^/]+#', 'https://other.example', $dirs[ $key ] );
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
	staticberg_source_test_assert( str_starts_with( $result, 'missing_reference|' ) && str_contains( $result, 'hello-source' ), 'A missing media file did not name the referencing file: ' . $result );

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

	// Features the source cannot preserve yet make export fail instead of silently dropping them.
	staticberg_source_test_wipe();
	staticberg_source_test_insert(
		array(
			'post_type'    => 'wp_navigation',
			'post_title'   => 'Menu',
			'post_content' => '<!-- wp:navigation-link {"label":"Docs","url":"/docs/"} /-->',
		)
	);
	try {
		( new SourceExporter() )->export( $staticberg_tmp . '/unsupported-export' );
		staticberg_source_test_assert( false, 'Export succeeded despite an unsupported site entity.' );
	} catch ( SourceException $exception ) {
		staticberg_source_test_assert( 'unsupported_feature' === $exception->get_error_code(), 'Unexpected error code ' . $exception->get_error_code() );
	}
	staticberg_source_test_assert( ! file_exists( $staticberg_tmp . '/unsupported-export' ), 'A failed export left output behind.' );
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
	$fixture = dirname( __DIR__ ) . '/fixtures/source';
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
}
