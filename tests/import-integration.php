<?php
/**
 * Exercises importing through the admin's REST endpoints inside the disposable wp-env site.
 *
 * Deletes the site's content.
 *
 * @package Staticberg\Tests
 */

use Staticberg\Build\BackgroundBuild;
use Staticberg\Build\BuildStore;
use Staticberg\Build\Renderer;
use Staticberg\Build\UrlParser;
use Staticberg\Source\ImportRecord;
use Staticberg\Source\SourceArchive;
use Staticberg\Source\SourceFilesystem;

require_once __DIR__ . '/integration-helpers.php';

/** Theme that only the test's own source provides. */
const STATICBERG_IMPORT_TEST_THEME = 'staticberg-import-test';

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
	$home     = UrlParser::parse( home_url( '/' ) );
	$endpoint = UrlParser::parse( Renderer::get_instance()->get_request_url() );
	$headers  = array( 'Host' => UrlParser::authority( $home ) );
	$body     = null;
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
	$response = wp_remote_request(
		add_query_arg( 'rest_route', '/staticberg/v1/import' . $route, UrlParser::origin( $endpoint, 'http' ) . '/' ),
		array(
			'method'  => $method,
			'headers' => $headers,
			'cookies' => isset( $login['cookie'] ) ? array( LOGGED_IN_COOKIE => $login['cookie'] ) : array(),
			'body'    => $body,
			'timeout' => 120,
		)
	);
	if ( is_wp_error( $response ) ) {
		throw new RuntimeException( esc_html( $response->get_error_message() ) );
	}
	// Another process handled it, so this one's cached options and posts are out of date.
	wp_cache_flush();

	return array( (int) wp_remote_retrieve_response_code( $response ), (array) json_decode( wp_remote_retrieve_body( $response ), true ) );
}

/**
 * Asserts that a request was refused for one reason.
 *
 * @param array{int, array<string, mixed>} $response Result of {@see staticberg_import_test_http()}.
 * @param int                              $expected_status Expected status.
 * @param string                           $code     Expected error code.
 * @param string                           $message  Failure details.
 */
function staticberg_import_test_refused( array $response, int $expected_status, string $code, string $message ): void {
	staticberg_source_test_assert( $expected_status === $response[0] && ( $response[1]['code'] ?? '' ) === $code, $message . ' Got ' . $response[0] . ': ' . wp_json_encode( $response[1] ) );
}

/**
 * Runs a Staticberg command in a new process, as the administrator.
 *
 * @param string $command Command after `staticberg`.
 * @throws RuntimeException When it fails.
 */
function staticberg_import_test_cli( string $command ): void {
	$result = WP_CLI::runcommand(
		'--user=admin staticberg ' . $command,
		array(
			'return'     => 'all',
			'exit_error' => false,
		)
	);
	staticberg_source_test_assert( 0 === $result->return_code, $command . ' failed: ' . $result->stderr . $result->stdout );
	wp_cache_flush();
}

/**
 * Describes what a refused request must leave alone.
 *
 * @return array{posts: array<int, string>, theme: string, title: string, uploads: array<int, string>} Site state.
 */
function staticberg_import_test_site(): array {
	wp_cache_flush();
	$posts = get_posts(
		array(
			'post_type'   => array( 'post', 'page', 'attachment' ),
			'post_status' => 'any',
			'numberposts' => -1,
			'orderby'     => 'ID',
		)
	);
	$years = glob( wp_get_upload_dir()['basedir'] . '/[0-9]*' );

	return array(
		'posts'   => wp_list_pluck( $posts, 'post_name' ),
		'theme'   => get_stylesheet(),
		'title'   => (string) get_option( 'blogname' ),
		'uploads' => array_merge( ...array_map( static fn( string $year ): array => array_keys( SourceFilesystem::list_files( $year ) ), (array) $years ), ...array( array() ) ),
	);
}

$store   = BuildStore::get_instance();
$scratch = trailingslashit( get_temp_dir() ) . 'staticberg-import-' . bin2hex( random_bytes( 4 ) );
$fixture = dirname( __DIR__ ) . '/fixtures/source';
$theme   = get_stylesheet();
$admin   = get_current_user_id();
$user    = 0;
$session = WP_Session_Tokens::get_instance( $admin );
$blocker = wp_get_upload_dir()['basedir'] . '/2026/10/photo.png';
// A must-use plugin reaches the web request that imports, which a filter added here would not.
$rejector = WPMU_PLUGIN_DIR . '/staticberg-import-test.php';
// A file of its own: for a couple of seconds PHP's opcode cache serves the old code of a path that is written again.
$slower = WPMU_PLUGIN_DIR . '/staticberg-import-test-slow.php';

try {
	staticberg_source_test_assert( 'twentytwentyfive' === $theme, 'Run this on a site with Twenty Twenty-Five active.' );
	$store->remove_all();
	delete_option( ImportRecord::OPTION );
	$expires                     = time() + HOUR_IN_SECONDS;
	$cookie                      = wp_generate_auth_cookie( $admin, $expires, 'logged_in', $session->create( $expires ) );
	$_COOKIE[ LOGGED_IN_COOKIE ] = $cookie;
	$login                       = array(
		'cookie' => $cookie,
		'nonce'  => wp_create_nonce( 'wp_rest' ),
	);
	$zip                         = $scratch . '/fixture.zip';
	SourceFilesystem::make_directory( $scratch );
	SourceArchive::create( $fixture, $zip );

	// Only an administrator with a nonce reaches the endpoints.
	$user = wp_create_user( 'staticberg-import-subscriber', wp_generate_password(), 'subscriber@example.org' );
	foreach ( array(
		0     => 401,
		$user => 403,
	) as $visitor => $expected ) {
		wp_set_current_user( $visitor );
		foreach ( array(
			array( 'GET', '/import' ),
			array( 'POST', '/import' ),
			array( 'POST', '/import/upload' ),
			array( 'DELETE', '/import/upload' ),
			array( 'POST', '/import/theme' ),
		) as list( $method, $route ) ) {
			$request = new WP_REST_Request( $method, '/staticberg/v1' . $route );
			$request->set_param( 'id', str_repeat( 'a', 16 ) );
			staticberg_source_test_assert( rest_do_request( $request )->get_status() === $expected, "{$method} {$route} must refuse user {$visitor} with {$expected}." );
		}
	}
	wp_set_current_user( $admin );
	staticberg_source_test_assert( 401 === staticberg_import_test_http( 'POST', '/upload', array( 'cookie' => $cookie ), array( 'file' => $zip ) )[0], 'A login cookie without a nonce must not upload.' );

	// A CLI import is the reference.
	staticberg_source_test_wipe();
	staticberg_import_test_cli( 'import --source=' . escapeshellarg( $zip ) . ' --yes' );
	staticberg_import_test_cli( 'export --output=' . escapeshellarg( $scratch . '/cli' ) );

	// The dashboard's three steps give the same site.
	staticberg_source_test_wipe();
	list( $answered, $state ) = staticberg_import_test_http( 'GET', '', $login );
	staticberg_source_test_assert( 200 === $answered && $state['available'] && ! $state['sampleContent'] && $state['maxUploadBytes'] > 0, 'An empty site must offer import: ' . wp_json_encode( $state ) );
	list( $answered, $upload ) = staticberg_import_test_http( 'POST', '/upload', $login, array( 'file' => $zip ) );
	staticberg_source_test_assert( 200 === $answered && 'none' === $upload['theme']['change'] && 4 === $upload['counts']['posts'], 'The upload must be described: ' . wp_json_encode( $upload ) );
	staticberg_source_test_assert( array() === staticberg_import_test_site()['posts'], 'Uploading must not change the site.' );
	list( $answered, $result ) = staticberg_import_test_http( 'POST', '/theme', $login, array( 'id' => $upload['id'] ) );
	staticberg_source_test_assert( 200 === $answered, 'The active theme must verify without confirmation: ' . wp_json_encode( $result ) );
	list( $answered, $result ) = staticberg_import_test_http( 'POST', '', $login, array( 'id' => $upload['id'] ) );
	staticberg_source_test_assert( 200 === $answered && 4 === $result['counts']['posts'], 'The import must succeed: ' . wp_json_encode( $result ) );
	staticberg_source_test_assert( ! is_file( $store->import_path( $upload['id'] ) ), 'An imported upload must be deleted.' );
	$last = staticberg_import_test_http( 'GET', '', $login )[1]['import'];
	staticberg_source_test_assert( 'succeeded' === $last['status'] && $upload['id'] === $last['id'], 'A finished import must be remembered: ' . wp_json_encode( $last ) );
	staticberg_import_test_cli( 'export --output=' . escapeshellarg( $scratch . '/dashboard' ) );
	staticberg_source_test_assert( staticberg_source_test_hashes( $scratch . '/cli' ) === staticberg_source_test_hashes( $scratch . '/dashboard' ), 'A dashboard import must equal a CLI import.' );

	// A server or proxy can drop a long request. The import carries on, and the screen can ask how it ended.
	staticberg_source_test_wipe();
	$upload = staticberg_import_test_http( 'POST', '/upload', $login, array( 'file' => $zip ) )[1];
	SourceFilesystem::write_file( $slower, "<?php\nadd_filter( 'wp_insert_attachment_data', static function ( \$data ) { sleep( 3 ); return \$data; } );\n" );
	$dropped = wp_remote_post(
		add_query_arg( 'rest_route', '/staticberg/v1/import', UrlParser::origin( UrlParser::parse( Renderer::get_instance()->get_request_url() ), 'http' ) . '/' ),
		array(
			'headers' => array(
				'Host'         => UrlParser::authority( UrlParser::parse( home_url( '/' ) ) ),
				'X-WP-Nonce'   => $login['nonce'],
				'Content-Type' => 'application/json',
			),
			'cookies' => array( LOGGED_IN_COOKIE => $login['cookie'] ),
			'body'    => wp_json_encode( array( 'id' => $upload['id'] ) ),
			'timeout' => 1,
		)
	);
	staticberg_source_test_assert( is_wp_error( $dropped ), 'The request was meant to be dropped before the import ended.' );
	$seen = array();
	for ( $check = 0; $check < 60; ++$check ) {
		$last            = staticberg_import_test_http( 'GET', '', $login )[1]['import'];
		$seen[]          = $last['status'];
		$still_importing = $upload['id'] === $last['id'] && 'running' === $last['status'];
		if ( ! $still_importing ) {
			break;
		}
		sleep( 1 );
	}
	wp_delete_file( $slower );
	staticberg_source_test_assert( 'running' === $seen[0] && 'succeeded' === end( $seen ) && $upload['id'] === $last['id'], 'A dropped import must be reported as running, then as completed: ' . implode( ', ', $seen ) );

	// A site with content is refused with a reason, and keeps nothing.
	$before                   = staticberg_import_test_site();
	list( $answered, $state ) = staticberg_import_test_http( 'GET', '', $login );
	staticberg_source_test_assert( 200 === $answered && ! $state['available'] && str_contains( $state['reason'], 'already has content' ), 'A site with content must say why import is unavailable: ' . wp_json_encode( $state ) );
	staticberg_import_test_refused( staticberg_import_test_http( 'POST', '/upload', $login, array( 'file' => $zip ) ), 409, 'staticberg_site_not_empty', 'A site with content must refuse an upload.' );
	staticberg_source_test_assert( staticberg_import_test_site() === $before && array() === (array) glob( $store->directory() . '/import/*' ), 'A refused upload must change and keep nothing.' );

	// An unsafe archive changes nothing and is not kept.
	staticberg_source_test_wipe();
	$before  = staticberg_import_test_site();
	$unsafe  = $scratch . '/unsafe.zip';
	$archive = new ZipArchive();
	SourceFilesystem::copy_file( $zip, $unsafe );
	staticberg_source_test_assert( true === $archive->open( $unsafe ) && $archive->addFromString( '../outside.txt', 'x' ) && $archive->close(), 'The unsafe ZIP must be written.' );
	list( $answered, $result ) = staticberg_import_test_http( 'POST', '/upload', $login, array( 'file' => $unsafe ) );
	staticberg_source_test_assert( 422 === $answered && ! $result['data']['partial'], 'An unsafe ZIP must be refused: ' . wp_json_encode( $result ) );
	$broken = $scratch . '/broken.zip';
	SourceFilesystem::write_file( $broken, 'not a ZIP' );
	list( $answered, $result ) = staticberg_import_test_http( 'POST', '/upload', $login, array( 'file' => $broken ) );
	staticberg_source_test_assert( 422 === $answered && 'The file is not a readable ZIP archive.' === $result['message'], 'A broken ZIP must be refused without its server path: ' . wp_json_encode( $result ) );
	staticberg_source_test_assert( staticberg_import_test_site() === $before && array() === (array) glob( $store->directory() . '/import/*' ), 'An unsafe ZIP must change and keep nothing.' );

	// Sample content and a new theme each need their own consent, and either one missing changes nothing.
	$local = $scratch . '/local';
	foreach ( SourceFilesystem::list_files( $fixture ) as $relative => $absolute ) {
		SourceFilesystem::copy_file( $absolute, $local . '/' . $relative );
	}
	$site          = json_decode( SourceFilesystem::read_file( $local . '/.staticberg/site.json' ), true );
	$site['theme'] = array(
		'source' => 'local',
		'slug'   => STATICBERG_IMPORT_TEST_THEME,
	);
	wp_delete_file( $local . '/.staticberg/site.json' );
	SourceFilesystem::write_file( $local . '/.staticberg/site.json', (string) wp_json_encode( $site ) );
	$theme_files = $local . '/themes/' . STATICBERG_IMPORT_TEST_THEME;
	SourceFilesystem::write_file( $theme_files . '/style.css', "/*\nTheme Name: Import test\n*/\n" );
	SourceFilesystem::write_file( $theme_files . '/templates/index.html', "<!-- wp:post-content /-->\n" );
	$local_zip = $scratch . '/local.zip';
	SourceArchive::create( $local, $local_zip );
	$installed = get_theme_root() . '/' . STATICBERG_IMPORT_TEST_THEME;

	staticberg_source_test_insert(
		array(
			'post_title' => 'Hello world!',
			'post_name'  => 'hello-world',
		)
	);
	$before                    = staticberg_import_test_site();
	list( $answered, $upload ) = staticberg_import_test_http( 'POST', '/upload', $login, array( 'file' => $local_zip ) );
	staticberg_source_test_assert( 200 === $answered && 'install' === $upload['theme']['change'] && $upload['sampleContent'], 'Both changes must be announced: ' . wp_json_encode( $upload ) );
	$upload_id = $upload['id'];
	staticberg_import_test_refused(
		staticberg_import_test_http(
			'POST',
			'/theme',
			$login,
			array(
				'id'           => $upload_id,
				'confirmTheme' => true,
			)
		),
		409,
		'staticberg_sample_content_present',
		'The theme must not be installed before sample content deletion is confirmed.'
	);
	staticberg_import_test_refused(
		staticberg_import_test_http(
			'POST',
			'/theme',
			$login,
			array(
				'id'                  => $upload_id,
				'removeSampleContent' => true,
			)
		),
		409,
		'staticberg_confirmation_required',
		'A new theme must not be installed without consent.'
	);
	staticberg_import_test_refused( staticberg_import_test_http( 'POST', '', $login, array( 'id' => $upload_id ) ), 422, 'staticberg_theme_mismatch', 'Import must not run without the theme.' );
	staticberg_source_test_assert( staticberg_import_test_site() === $before && ! file_exists( $installed ), 'Declining must change nothing.' );

	// A running build or another import step blocks every step.
	BackgroundBuild::get_instance()->start( 'https://example.org/project/' );
	staticberg_import_test_refused( staticberg_import_test_http( 'POST', '', $login, array( 'id' => $upload_id ) ), 409, 'staticberg_build_running', 'Import must wait for a build.' );
	BackgroundBuild::get_instance()->cancel();
	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
	WP_Upgrader::create_lock( 'staticberg_import' );
	staticberg_import_test_refused( staticberg_import_test_http( 'POST', '', $login, array( 'id' => $upload_id ) ), 409, 'staticberg_import_running', 'Only one import step may run.' );
	WP_Upgrader::release_lock( 'staticberg_import' );
	staticberg_import_test_refused( staticberg_import_test_http( 'POST', '', $login, array( 'id' => str_repeat( 'b', 16 ) ) ), 404, 'staticberg_no_upload', 'An unknown upload must be refused.' );

	// With both confirmed, the theme from the ZIP is installed and activated.
	list( $answered, $result ) = staticberg_import_test_http(
		'POST',
		'/theme',
		$login,
		array(
			'id'                  => $upload_id,
			'confirmTheme'        => true,
			'removeSampleContent' => true,
		)
	);
	staticberg_source_test_assert( 200 === $answered && $result['installed'] && STATICBERG_IMPORT_TEST_THEME === get_option( 'stylesheet' ), 'The confirmed theme must be active: ' . wp_json_encode( $result ) );
	staticberg_source_test_assert( staticberg_import_test_site()['posts'] === $before['posts'], 'Installing the theme must not delete content.' );

	// A leftover upload is found before anything changes.
	$consented = array(
		'id'                  => $upload_id,
		'removeSampleContent' => true,
	);
	SourceFilesystem::write_file( $blocker, 'leftover' );
	$with_blocker              = staticberg_import_test_site();
	list( $answered, $result ) = staticberg_import_test_http( 'POST', '', $login, $consented );
	staticberg_source_test_assert( 409 === $answered && ! $result['data']['partial'] && str_contains( $result['message'], 'public/media/2026/10/photo.png' ), 'A leftover upload must be refused: ' . wp_json_encode( $result ) );
	staticberg_source_test_assert( staticberg_import_test_site() === $with_blocker, 'A refused import must change nothing.' );
	wp_delete_file( $blocker );

	// So is a folder WordPress cannot write to, without showing where it is on the server. A file in its place
	// stands in for one, because Docker Desktop's file sharing does not enforce read-only modes.
	SourceFilesystem::remove_tree( dirname( $blocker ) );
	SourceFilesystem::write_file( dirname( $blocker ), 'not a folder' );
	$with_blocker              = staticberg_import_test_site();
	list( $answered, $result ) = staticberg_import_test_http( 'POST', '', $login, $consented );
	staticberg_source_test_assert( 422 === $answered && ! $result['data']['partial'] && str_contains( $result['message'], '"uploads/2026/10"' ) && ! str_contains( $result['message'], ABSPATH ), 'An unwritable folder must be refused: ' . wp_json_encode( $result ) );
	staticberg_source_test_assert( staticberg_import_test_site() === $with_blocker, 'A refused import must change nothing.' );
	wp_delete_file( dirname( $blocker ) );
	$state = staticberg_import_test_http( 'GET', '', $login )[1];
	staticberg_source_test_assert( $state['available'] && 'failed' === $state['import']['status'] && ! $state['import']['partial'], 'A failure that changed nothing must allow another try: ' . wp_json_encode( $state ) );

	// A failure after the site started changing is reported as partial. Only WordPress itself can still cause one.
	SourceFilesystem::write_file( $rejector, "<?php\nadd_filter( 'wp_insert_post_empty_content', static fn( \$empty, \$post ) => 'attachment' === \$post['post_type'] ? true : \$empty, 10, 2 );\n" );
	list( $answered, $result ) = staticberg_import_test_http(
		'POST',
		'',
		$login,
		array(
			'id'                  => $upload_id,
			'removeSampleContent' => true,
		)
	);
	staticberg_source_test_assert( $answered >= 400 && $result['data']['partial'] && str_contains( $result['message'], 'Reset it' ), 'A partial import must say to reset: ' . wp_json_encode( $result ) );
	wp_delete_file( $rejector );

	// The site remembers it, so the screen does not offer to import over what is left.
	$state = staticberg_import_test_http( 'GET', '', $login )[1];
	staticberg_source_test_assert( ! $state['available'] && 'failed' === $state['import']['status'] && $state['import']['partial'] && str_contains( $state['reason'], 'stopped partway' ), 'A partial import must be remembered: ' . wp_json_encode( $state ) );
	staticberg_import_test_refused( staticberg_import_test_http( 'POST', '/upload', $login, array( 'file' => $zip ) ), 409, 'staticberg_partial_import', 'A partly imported site must refuse an upload.' );
	staticberg_import_test_refused( staticberg_import_test_http( 'POST', '', $login, $consented ), 409, 'staticberg_partial_import', 'A partly imported site must refuse another try.' );

	// A request that was stopped leaves its record running without the lock; a running one holds it.
	ImportRecord::start( $upload_id );
	ImportRecord::mark_changing();
	$last = staticberg_import_test_http( 'GET', '', $login )[1]['import'];
	staticberg_source_test_assert( 'interrupted' === $last['status'] && $last['partial'], 'A stopped import must be told apart: ' . wp_json_encode( $last ) );
	WP_Upgrader::create_lock( 'staticberg_import' );
	$state = staticberg_import_test_http( 'GET', '', $login )[1];
	WP_Upgrader::release_lock( 'staticberg_import' );
	staticberg_source_test_assert( 'running' === $state['import']['status'] && ! $state['available'], 'A running import must be reported: ' . wp_json_encode( $state ) );

	list( $answered ) = staticberg_import_test_http( 'DELETE', '/upload', $login );
	staticberg_source_test_assert( 200 === $answered && array() === (array) glob( $store->directory() . '/import/*' ), 'Discarding must delete the upload.' );

	WP_CLI::success( 'Dashboard import matches a CLI import, and refused imports change nothing.' );
} finally {
	foreach ( array( $blocker, dirname( $blocker ), $rejector, $slower ) as $leftover ) {
		if ( is_file( $leftover ) ) {
			wp_delete_file( $leftover );
		}
	}
	staticberg_source_test_wipe();
	// The forced partial import copies a file that gets no attachment record, so the wipe cannot know about it.
	foreach ( array_keys( SourceFilesystem::list_files( $fixture . '/public/media' ) ) as $relative ) {
		if ( is_file( wp_get_upload_dir()['basedir'] . '/' . $relative ) ) {
			wp_delete_file( wp_get_upload_dir()['basedir'] . '/' . $relative );
		}
	}
	switch_theme( $theme );
	SourceFilesystem::remove_tree( get_theme_root() . '/' . STATICBERG_IMPORT_TEST_THEME );
	SourceFilesystem::remove_tree( $scratch );
	$store->remove_all();
	delete_option( 'staticberg_themes' );
	delete_option( ImportRecord::OPTION );
	if ( is_int( $user ) && $user > 0 ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $user );
	}
}
