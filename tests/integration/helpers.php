<?php
/**
 * Helpers shared by the wp-env integration scripts.
 *
 * @package Staticberg\Tests
 */

use Staticberg\Build\BuildService;
use Staticberg\Build\BuildStore;
use Staticberg\Build\Renderer;
use Staticberg\Build\UrlParser;
use Staticberg\Source\DocsImporter;
use Staticberg\Source\GeneratedPages;
use Staticberg\Source\SourceException;
use Staticberg\Source\SourceExporter;
use Staticberg\Source\SourceFilesystem;
use Staticberg\Source\SourceImporter;

// An export always records the site's address, and fails without one. These scripts run against the developer's own
// site, so the address they need is saved for the run and the site's own is put back when the process ends.
$staticberg_helper_saved_destination = get_option( BuildStore::DESTINATION_OPTION, null );
update_option( BuildStore::DESTINATION_OPTION, 'https://example.org/project/', false );
register_shutdown_function(
	static function () use ( $staticberg_helper_saved_destination ): void {
		if ( null === $staticberg_helper_saved_destination ) {
			delete_option( BuildStore::DESTINATION_OPTION );
		} else {
			update_option( BuildStore::DESTINATION_OPTION, $staticberg_helper_saved_destination, false );
		}
	}
);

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
 * Builds the array a `pre_http_request` filter answers a request with.
 *
 * @param int                   $status   HTTP status.
 * @param string                $body     Response body.
 * @param array<string, string> $headers  Response headers.
 * @param string|null           $filename File the response was streamed to, for a download.
 * @return array<string, mixed> WordPress HTTP response.
 */
function staticberg_test_http_response( int $status, string $body = '', array $headers = array(), ?string $filename = null ): array {
	return array(
		'headers'  => $headers,
		'body'     => $body,
		'response' => array(
			'code'    => $status,
			'message' => get_status_header_desc( $status ),
		),
		'cookies'  => array(),
		'filename' => $filename,
	);
}

/**
 * Builds a ZIP package whose entries all sit under one wrapper directory.
 *
 * @param string                $zip_path New ZIP.
 * @param string                $wrapper  Wrapper directory name, or empty for none.
 * @param array<string, string> $files    Path inside the wrapper => contents.
 */
function staticberg_test_package( string $zip_path, string $wrapper, array $files ): void {
	$zip = new ZipArchive();
	staticberg_source_test_assert( true === $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'Could not create a fixture package.' );
	foreach ( $files as $relative => $contents ) {
		$zip->addFromString( ltrim( $wrapper . '/' . $relative, '/' ), $contents );
	}
	$zip->close();
}

/**
 * Sends a real HTTP request to one of the plugin's REST endpoints.
 *
 * @param string                $route     Route under the plugin's namespace.
 * @param array<string, mixed>  $arguments Arguments for wp_remote_request().
 * @param array<string, string> $query     Extra query arguments.
 * @return array<string, mixed> WordPress HTTP response.
 * @throws RuntimeException When the request fails.
 */
function staticberg_test_request( string $route, array $arguments, array $query = array() ): array {
	$endpoint             = UrlParser::parse( Renderer::get_instance()->get_request_url() );
	$arguments['headers'] = array( 'Host' => UrlParser::authority( UrlParser::parse( home_url( '/' ) ) ) ) + ( $arguments['headers'] ?? array() );
	$response             = wp_remote_request( add_query_arg( array( 'rest_route' => '/staticberg/v1' . $route ) + $query, UrlParser::origin( $endpoint, 'http' ) . '/' ), $arguments );
	if ( is_wp_error( $response ) ) {
		throw new RuntimeException( esc_html( $response->get_error_message() ) );
	}

	return $response;
}

/**
 * Deletes every post, attachment, category, and tag so the site counts as empty.
 */
function staticberg_source_test_wipe(): void {
	// Commands run in separate processes change the database without clearing this process's cached queries.
	wp_cache_flush();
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
	// Design records are not searchable, so `any` skips them.
	foreach ( get_posts(
		array(
			'post_type'   => array( 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_block', 'wp_font_family', 'wp_font_face' ),
			'post_status' => 'any',
			'numberposts' => -1,
			'fields'      => 'ids',
		)
	) as $post_id ) {
		wp_delete_post( $post_id, true );
	}
	WP_Theme_JSON_Resolver::clean_cached_data();
	delete_option( 'site_logo' );
	delete_option( 'site_icon' );
	foreach ( get_terms(
		array(
			'taxonomy'   => array_merge(
				array( 'category', 'post_tag', 'wp_pattern_category' ),
				array_values(
					get_taxonomies(
						array(
							'public'   => true,
							'_builtin' => false,
						)
					)
				)
			),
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
	// Images of Markdown documents are plain files, and a leftover one makes the next import refuse.
	SourceFilesystem::remove_tree( wp_get_upload_dir()['basedir'] . '/' . DocsImporter::UPLOAD_FOLDER );
	delete_option( GeneratedPages::OPTION );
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
			$contents = (string) preg_replace( '#(wp-image-|postid-|page-id-|parent-pageid-|attachment-|post-|page-|category-|tag-|term-|\?p=|\?page_id=|"id":|/wp/v2/\w+/|name="comment_post_ID" value="|data-id=")\d+#', '$1N', $contents );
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
	$length = min( strlen( $left ), strlen( $right ) );
	for ( $position = 0; $position < $length && $left[ $position ] === $right[ $position ]; ++$position ) {
		continue;
	}
	$start = max( 0, $position - 80 );

	return 'A: ' . substr( $left, $start, 240 ) . ' | B: ' . substr( $right, $start, 240 );
}

/**
 * Sends a real HTTP request to an import endpoint, since PHP only accepts uploaded files that way.
 *
 * @param string                                         $method  HTTP method.
 * @param string                                         $route   Route under `/import`.
 * @param array<string, string>                          $login   `cookie` and `nonce`; either may be missing.
 * @param array<string, bool|string>|array{file: string} $params Parameters, or `file` with a path to upload.
 * @return array{int, array<string, mixed>} Status and decoded response.
 * @throws RuntimeException When the request fails.
 */
function staticberg_import_test_http( string $method, string $route, array $login, array $params = array() ): array {
	$headers = array();
	$body    = null;
	if ( isset( $login['nonce'] ) ) {
		$headers['X-WP-Nonce'] = $login['nonce'];
	}
	if ( isset( $params['file'] ) ) {
		$boundary                = 'staticberg' . bin2hex( random_bytes( 8 ) );
		$headers['Content-Type'] = 'multipart/form-data; boundary=' . $boundary;
		$body                    = "--{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"source.zip\"\r\nContent-Type: application/zip\r\n\r\n"
			. SourceFilesystem::read_file( $params['file'] ) . "\r\n--{$boundary}--\r\n";
	} elseif ( array() !== $params ) {
		$headers['Content-Type'] = 'application/json';
		$body                    = wp_json_encode( $params );
	}
	$response = staticberg_test_request(
		'/import' . $route,
		array(
			'method'  => $method,
			'headers' => $headers,
			'cookies' => isset( $login['cookie'] ) ? array( LOGGED_IN_COOKIE => $login['cookie'] ) : array(),
			'body'    => $body,
			'timeout' => 120,
		)
	);
	// Another process handled it, so this one's cached options and posts are out of date.
	wp_cache_flush();

	return array( (int) wp_remote_retrieve_response_code( $response ), (array) json_decode( wp_remote_retrieve_body( $response ), true ) );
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

/**
 * Runs an export and returns the failure code, or '' on success.
 *
 * @param string $destination New directory.
 * @return string Error code and message joined by `|`.
 */
function staticberg_source_test_export_code( string $destination ): string {
	try {
		( new SourceExporter() )->export( $destination );
	} catch ( SourceException $exception ) {
		return $exception->get_error_code() . '|' . $exception->getMessage() . '|' . $exception->get_source_path();
	}

	return '';
}

/**
 * Asserts that two builds contain the same files with equivalent content.
 *
 * @param array<string, string> $build_a Original build.
 * @param array<string, string> $build_b Rebuilt site.
 */
function staticberg_source_test_assert_same_build( array $build_a, array $build_b ): void {
	staticberg_source_test_assert( array_keys( $build_a ) === array_keys( $build_b ), 'The built sites contain different files.' );
	$different = array_keys( array_diff_assoc( $build_a, $build_b ) );
	staticberg_source_test_assert( array() === $different, 'The built sites differ in: ' . implode( ', ', $different ) . '. ' . implode( ' ## ', array_map( static fn( string $file ): string => $file . ' -> ' . staticberg_source_test_first_difference( $build_a[ $file ], $build_b[ $file ] ), array_slice( $different, 0, 4 ) ) ) );
}
