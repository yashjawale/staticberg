<?php
/**
 * Exercises the admin's background build and REST endpoints inside the disposable wp-env site.
 *
 * Deletes the site's content.
 *
 * @package Staticberg\Tests
 */

use Staticberg\Build\BackgroundBuild;
use Staticberg\Build\BuildLock;
use Staticberg\Build\BuildScheduler;
use Staticberg\Build\BuildStore;
use Staticberg\Build\PrivateDirectory;
use Staticberg\Build\RenderException;
use Staticberg\Build\SourceStore;
use Staticberg\Source\SourceFilesystem;

require_once __DIR__ . '/helpers.php';

/** Public URL the test builds publish to. */
const STATICBERG_DASHBOARD_TEST_DESTINATION = 'https://example.org/project/';

/**
 * Advances the running build one unit at a time, as if every request stopped at once.
 *
 * @return array{array<string, mixed>, int} The finished record and how many calls it took.
 * @throws RuntimeException When the build does not finish.
 */
function staticberg_dashboard_test_run(): array {
	for ( $calls = 1; $calls < 2000; ++$calls ) {
		$job = BackgroundBuild::get_instance()->advance( 0.0 );
		if ( 'running' !== $job['status'] ) {
			return array( $job, $calls );
		}
	}
	throw new RuntimeException( 'The background build did not finish.' );
}

/**
 * Starts a build and returns the stable code it was refused with.
 *
 * @param string $destination Public URL.
 * @return string Error code, or an empty string when the build started.
 */
function staticberg_dashboard_test_start_code( string $destination = STATICBERG_DASHBOARD_TEST_DESTINATION ): string {
	try {
		BackgroundBuild::get_instance()->start( $destination );
	} catch ( RenderException $exception ) {
		return $exception->get_error_code();
	}

	return '';
}

/**
 * Sends a REST request inside this process as the current user.
 *
 * @param string                $method HTTP method.
 * @param string                $route  Route under the plugin's namespace.
 * @param array<string, string> $params Request parameters.
 * @return WP_REST_Response Response.
 */
function staticberg_dashboard_test_rest( string $method, string $route, array $params = array() ): WP_REST_Response {
	$request = new WP_REST_Request( $method, '/staticberg/v1' . $route );
	foreach ( $params as $name => $value ) {
		$request->set_param( $name, $value );
	}

	return rest_do_request( $request );
}

/**
 * Sends a real HTTP request to a plugin endpoint.
 *
 * @param string                $route   Route under the plugin's namespace.
 * @param array<string, string> $query   Extra query arguments.
 * @param array<string, string> $cookies Cookies to send.
 * @return array<string, mixed> WordPress HTTP response.
 * @throws RuntimeException When the request fails.
 */
function staticberg_dashboard_test_http( string $route, array $query = array(), array $cookies = array() ): array {
	return staticberg_test_request(
		$route,
		array(
			'cookies' => $cookies,
			'timeout' => 30,
		),
		$query
	);
}

/**
 * Lists the changes since the last build as `change kind title` lines.
 *
 * @return list<string> Changes.
 */
function staticberg_dashboard_test_changes(): array {
	// Each real request starts without these caches.
	wp_clean_theme_json_cache();

	return array_map(
		static fn( array $change ): string => trim( $change['change'] . ' ' . $change['kind'] . ' ' . $change['title'] ),
		BackgroundBuild::get_instance()->changes()
	);
}

/**
 * Reads every file of a directory with publish times normalized.
 *
 * @param string $directory Build output.
 * @return array<string, string> Relative path => content.
 */
function staticberg_dashboard_test_snapshot( string $directory ): array {
	$files = array();
	foreach ( SourceFilesystem::list_files( $directory ) as $relative => $absolute ) {
		$files[ $relative ] = (string) preg_replace( '#<(pubDate|lastBuildDate|updated|lastmod)>[^<]*</\1>#', '<$1>T</$1>', SourceFilesystem::read_file( $absolute ) );
	}
	ksort( $files );

	return $files;
}

$builds  = BackgroundBuild::get_instance();
$store   = BuildStore::get_instance();
$scratch = trailingslashit( get_temp_dir() ) . 'staticberg-dashboard-' . bin2hex( random_bytes( 4 ) );
$admin   = get_current_user_id();
$user    = 0;
$session = WP_Session_Tokens::get_instance( $admin );
$created = array();

// The test drives every step itself; a real WP-Cron request would move the build at an unpredictable time.
$spawned     = 0;
$block_spawn = static function ( $response, array $args, string $url ) use ( &$spawned ) {
	if ( ! str_contains( $url, 'wp-cron.php' ) ) {
		return $response;
	}
	++$spawned;

	return staticberg_test_http_response( 200 );
};
add_filter( 'pre_http_request', $block_spawn, 10, 3 );
// The filter covers this process only. The web server also runs due events when the renderer requests a page, and a
// step it starts takes the build lock. Core starts none while its cron lock is held, so hold it, dated ahead to last.
set_transient( 'doing_cron', sprintf( '%.22F', microtime( true ) + 9 * MINUTE_IN_SECONDS ) );

try {
	staticberg_source_test_wipe();
	BuildScheduler::get_instance()->unschedule();
	$store->remove_all();
	$created['post'] = staticberg_source_test_insert(
		array(
			'post_title'   => 'Winter birds',
			'post_content' => '<!-- wp:paragraph --><p>Robins stay.</p><!-- /wp:paragraph -->',
		)
	);
	// WordPress's own sample page links to the dashboard like this.
	$created['page'] = staticberg_source_test_insert(
		array(
			'post_type'    => 'page',
			'post_title'   => 'About',
			'post_content' => '<!-- wp:paragraph --><p>Go to <a href="' . esc_url( admin_url() ) . '">your dashboard</a>.</p><!-- /wp:paragraph -->',
		)
	);

	// Only administrators may use the endpoints.
	$user      = wp_insert_user(
		array(
			'user_login' => 'staticberg-subscriber',
			'user_pass'  => wp_generate_password(),
			'role'       => 'subscriber',
		)
	);
	$endpoints = array(
		array( 'GET', '/build' ),
		array( 'POST', '/build' ),
		array( 'DELETE', '/build' ),
		array( 'POST', '/build/advance' ),
		array( 'GET', '/build/download' ),
		array( 'POST', '/settings' ),
		array( 'GET', '/source' ),
		array( 'POST', '/source' ),
		array( 'GET', '/source/download' ),
	);
	foreach ( array(
		0     => 401,
		$user => 403,
	) as $visitor => $expected ) {
		wp_set_current_user( $visitor );
		foreach ( $endpoints as list( $method, $route ) ) {
			$response = staticberg_dashboard_test_rest( $method, $route, array( 'destinationUrl' => STATICBERG_DASHBOARD_TEST_DESTINATION ) );
			staticberg_source_test_assert( $expected === $response->get_status(), "{$method} {$route} must refuse user {$visitor} with {$expected}." );
		}
	}
	staticberg_source_test_assert( null === $store->job(), 'A refused request must not start a build.' );
	wp_set_current_user( $admin );
	staticberg_source_test_assert( 404 === staticberg_dashboard_test_rest( 'GET', '/build/download' )->get_status(), 'There must be nothing to download before the first build.' );
	staticberg_source_test_assert( 400 === staticberg_dashboard_test_rest( 'POST', '/build', array( 'destinationUrl' => 'ftp://example.org/' ) )->get_status(), 'An invalid destination must be refused.' );

	// Starting over REST schedules the build and refuses a second one; cancelling leaves no output.
	$response = staticberg_dashboard_test_rest( 'POST', '/build', array( 'destinationUrl' => STATICBERG_DASHBOARD_TEST_DESTINATION ) );
	$job      = $response->get_data()['job'];
	staticberg_source_test_assert( 200 === $response->get_status() && 'running' === $job['status'], 'The build must start.' );
	staticberg_source_test_assert( 1 === $spawned && false !== wp_next_scheduled( BuildScheduler::HOOK, array( $job['id'] ) ), 'Starting must hand the build to WP-Cron.' );
	BuildScheduler::get_instance()->unschedule();
	staticberg_source_test_assert( 409 === staticberg_dashboard_test_rest( 'POST', '/build', array( 'destinationUrl' => STATICBERG_DASHBOARD_TEST_DESTINATION ) )->get_status(), 'A second build must not start alongside the first.' );
	$builds->advance( 0.0 );
	$response = staticberg_dashboard_test_rest( 'DELETE', '/build' );
	staticberg_source_test_assert( 'cancelled' === $response->get_data()['job']['status'], 'The build must cancel: ' . wp_json_encode( $response->get_data()['job'] ) );
	staticberg_source_test_assert( ! is_dir( $store->job_directory( $job['id'] ) ), 'A cancelled build must leave no output.' );
	staticberg_source_test_assert( null === $store->last_build(), 'A cancelled build must not become downloadable.' );

	// Core caches a released lock as missing. Taken again, it must still read as held.
	$lock = BuildLock::get_instance();
	$lock->acquire();
	$lock->release();
	$lock->acquire();
	staticberg_source_test_assert( $lock->is_active(), 'A lock taken again after a release must read as held.' );
	$lock->release();

	// Another process takes the lock and is killed, leaving only its database row behind.
	global $wpdb;
	$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plants the row another process leaves; no API writes it alone.
		$wpdb->options,
		array(
			'option_name'  => 'staticberg_build.lock',
			'option_value' => time() - DAY_IN_SECONDS,
			'autoload'     => 'off',
		)
	);
	staticberg_source_test_assert( $lock->acquire(), 'An expired lock must be taken over, though this process last saw it released.' );
	$lock->release();

	// A step held by another process is left alone, then the build resumes one unit per call.
	staticberg_source_test_assert( '' === staticberg_dashboard_test_start_code(), 'A new build must start after a cancelled one.' );
	$before = $store->job();
	BuildLock::get_instance()->acquire();
	staticberg_source_test_assert( $builds->advance( 0.0 ) === $before, 'A locked build must not move.' );
	staticberg_source_test_assert( 'build_running' === staticberg_dashboard_test_start_code(), 'A locked build must not be replaced.' );
	$asked = microtime( true );
	do_action( BuildScheduler::HOOK, $before['id'] );
	staticberg_source_test_assert( microtime( true ) - $asked >= BuildScheduler::LOCKED_PAUSE, 'A cron step that finds the build locked must pause before asking for the next.' );
	staticberg_source_test_assert( $store->job() === $before && false !== wp_next_scheduled( BuildScheduler::HOOK, array( $before['id'] ) ), 'A locked cron step must leave the build as it is and ask again.' );
	BuildScheduler::get_instance()->unschedule();
	BuildLock::get_instance()->release();
	list( $job, $calls ) = staticberg_dashboard_test_run();
	staticberg_source_test_assert( 'succeeded' === $job['status'], 'A default Twenty Twenty-Five site with posts must pass validation: ' . wp_json_encode( $job ) );
	staticberg_source_test_assert( $calls > 5, 'The build must be split into steps.' );
	$first = $store->last_build();
	$codes = array_column( $first['problems'], 'code' );
	staticberg_source_test_assert( in_array( 'author_archive_link_removed', $codes, true ) && in_array( 'admin_link_removed', $codes, true ), 'Removed links must be reported as adjustments: ' . implode( ', ', $codes ) );
	staticberg_source_test_assert( ! is_dir( $store->job_directory( $first['id'] ) ), 'A finished build must remove its working files.' );

	// The admin's ZIP holds what a CLI build of the same site produces.
	$zip = new ZipArchive();
	staticberg_source_test_assert( true === $zip->open( $store->archive_path( $first['id'] ) ) && $zip->extractTo( $scratch . '/admin' ), 'The build ZIP must open.' );
	$zip->close();
	$result = WP_CLI::runcommand(
		'staticberg build --destination=' . escapeshellarg( STATICBERG_DASHBOARD_TEST_DESTINATION ) . ' --output=' . escapeshellarg( $scratch . '/cli' ),
		array(
			'return'     => 'all',
			'exit_error' => false,
		)
	);
	staticberg_source_test_assert( 0 === $result->return_code, 'The CLI build failed: ' . $result->stderr . $result->stdout );
	staticberg_source_test_assert_same_build( staticberg_dashboard_test_snapshot( $scratch . '/cli' ), staticberg_dashboard_test_snapshot( $scratch . '/admin' ) );

	// A finished build is up to date; saving without a change keeps it that way.
	staticberg_source_test_assert( STATICBERG_DASHBOARD_TEST_DESTINATION === $store->destination_url(), 'Starting a build must save its address.' );
	staticberg_source_test_assert( array() === staticberg_dashboard_test_changes(), 'A new build must be up to date: ' . implode( ', ', staticberg_dashboard_test_changes() ) );
	wp_update_post( array( 'ID' => $created['post'] ) );
	staticberg_source_test_assert( array() === staticberg_dashboard_test_changes(), 'Saving a post without editing it is not a change.' );

	// Posts, menus, styles, settings, removals, and the address each mark the build out of date.
	wp_update_post(
		array(
			'ID'           => $created['post'],
			'post_content' => '<!-- wp:paragraph --><p>Robins and wrens stay.</p><!-- /wp:paragraph -->',
		)
	);
	$created['menu']  = staticberg_source_test_insert(
		array(
			'post_type'    => 'wp_navigation',
			'post_title'   => 'Main menu',
			'post_content' => '<!-- wp:navigation-link {"label":"Home","url":"/"} /-->',
		)
	);
	$created['style'] = staticberg_source_test_insert(
		array(
			'post_type'    => 'wp_global_styles',
			'post_name'    => 'wp-global-styles-' . get_stylesheet(),
			'post_title'   => 'Custom Styles',
			'post_content' => '{"version":3,"isGlobalStylesUserThemeJSON":true,"styles":{"color":{"background":"#fff4cc"}}}',
		)
	);
	wp_set_object_terms( $created['style'], get_stylesheet(), 'wp_theme' );
	$tagline = get_option( 'blogdescription' );
	update_option( 'blogdescription', 'Changed for the test' );
	$changes = staticberg_dashboard_test_changes();
	foreach ( array( 'edited post Winter birds', 'added wp_navigation Main menu', 'edited styles', 'edited settings' ) as $expected ) {
		staticberg_source_test_assert( in_array( $expected, $changes, true ), "The changes must include '{$expected}': " . implode( ', ', $changes ) );
	}
	$listed = staticberg_dashboard_test_rest( 'GET', '/build' )->get_data()['lastBuild'];
	staticberg_source_test_assert( count( $changes ) === $listed['changes']['total'] && ! isset( $listed['snapshot'] ), 'The status must list the changes and not the snapshot.' );
	wp_delete_post( $created['menu'], true );
	wp_delete_post( $created['style'], true );
	update_option( 'blogdescription', $tagline );
	wp_update_post(
		array(
			'ID'           => $created['post'],
			'post_content' => '<!-- wp:paragraph --><p>Robins stay.</p><!-- /wp:paragraph -->',
		)
	);
	staticberg_source_test_assert( array() === staticberg_dashboard_test_changes(), 'Undone edits leave the build up to date: ' . implode( ', ', staticberg_dashboard_test_changes() ) );
	stick_post( $created['post'] );
	staticberg_source_test_assert( array( 'edited post Winter birds' ) === staticberg_dashboard_test_changes(), 'Making a post sticky must count as an edit: ' . implode( ', ', staticberg_dashboard_test_changes() ) );
	unstick_post( $created['post'] );
	staticberg_source_test_assert( array() === staticberg_dashboard_test_changes(), 'Unsticking it again leaves the build up to date: ' . implode( ', ', staticberg_dashboard_test_changes() ) );
	wp_update_post(
		array(
			'ID'          => $created['page'],
			'post_status' => 'draft',
		)
	);
	staticberg_source_test_assert( array( 'removed page About' ) === staticberg_dashboard_test_changes(), 'Unpublishing must count as removal: ' . implode( ', ', staticberg_dashboard_test_changes() ) );
	wp_publish_post( $created['page'] );
	staticberg_source_test_assert( 400 === staticberg_dashboard_test_rest( 'POST', '/settings', array( 'destinationUrl' => 'not a url' ) )->get_status(), 'Settings must refuse an invalid address.' );
	staticberg_dashboard_test_rest( 'POST', '/settings', array( 'destinationUrl' => 'https://example.org/elsewhere/' ) );
	staticberg_source_test_assert( 'https://example.org/elsewhere/' === $store->destination_url() && array( 'edited address' ) === staticberg_dashboard_test_changes(), 'A new address must mark the build out of date.' );
	staticberg_dashboard_test_rest( 'POST', '/settings', array( 'destinationUrl' => STATICBERG_DASHBOARD_TEST_DESTINATION ) );

	// An edit made while a build runs is newer than that build.
	staticberg_dashboard_test_start_code();
	$builds->advance( 0.0 );
	$created['late'] = staticberg_source_test_insert( array( 'post_title' => 'Late news' ) );
	staticberg_dashboard_test_run();
	$first = $store->last_build();
	staticberg_source_test_assert( in_array( 'added post Late news', staticberg_dashboard_test_changes(), true ), 'A post published during a build must show as new.' );
	wp_delete_post( $created['late'], true );

	// The download needs both the login cookie and the REST nonce.
	$expires                     = time() + HOUR_IN_SECONDS;
	$cookie                      = wp_generate_auth_cookie( $admin, $expires, 'logged_in', $session->create( $expires ) );
	$_COOKIE[ LOGGED_IN_COOKIE ] = $cookie;
	$nonce                       = wp_create_nonce( 'wp_rest' );
	$cookies                     = array( LOGGED_IN_COOKIE => $cookie );
	staticberg_source_test_assert( 401 === wp_remote_retrieve_response_code( staticberg_dashboard_test_http( '/build/download' ) ), 'A visitor must not download the build.' );
	staticberg_source_test_assert( 401 === wp_remote_retrieve_response_code( staticberg_dashboard_test_http( '/build/download', array(), $cookies ) ), 'A login cookie without a nonce must not download the build.' );
	$response = staticberg_dashboard_test_http( '/build/download', array( '_wpnonce' => $nonce ), $cookies );
	staticberg_source_test_assert( 200 === wp_remote_retrieve_response_code( $response ) && SourceFilesystem::read_file( $store->archive_path( $first['id'] ) ) === wp_remote_retrieve_body( $response ), 'An administrator must download the kept ZIP.' );

	// A broken link and a page that cannot be rendered are reported together, and the previous build is kept.
	$created['broken'] = staticberg_source_test_insert(
		array(
			'post_title'   => 'Broken links',
			'post_content' => '<!-- wp:paragraph --><p><a href="' . esc_url( home_url( '/missing-page/' ) ) . '">Gone</a></p><!-- /wp:paragraph -->',
		)
	);
	$failing           = static function ( $response, array $args, string $url ) {
		return str_contains( $url, '/about/' )
			? staticberg_test_http_response( 500 )
			: $response;
	};
	add_filter( 'pre_http_request', $failing, 10, 3 );
	staticberg_source_test_assert( '' === staticberg_dashboard_test_start_code(), 'The build must start.' );
	list( $job ) = staticberg_dashboard_test_run();
	remove_filter( 'pre_http_request', $failing, 10 );
	staticberg_source_test_assert( 'failed' === $job['status'] && 'problems' === $job['errorCode'], 'A broken link must fail the build: ' . wp_json_encode( $job ) );
	$problems = array_column( staticberg_dashboard_test_rest( 'GET', '/build' )->get_data()['job']['problems'], null, 'code' );
	staticberg_source_test_assert( isset( $problems['broken_link'], $problems['unexpected_status'] ), 'Both problems must be reported: ' . implode( ', ', array_keys( $problems ) ) );
	staticberg_source_test_assert( str_contains( $problems['broken_link']['title'], 'Broken links' ) && str_contains( $problems['broken_link']['editUrl'], 'post=' . $created['broken'] ), 'The problem must name the post and link to it: ' . wp_json_encode( $problems['broken_link'] ) );
	staticberg_source_test_assert( $store->last_build()['id'] === $first['id'] && ! is_dir( $store->job_directory( $job['id'] ) ), 'A failed build must leave only the previous one.' );
	wp_delete_post( $created['broken'], true );

	// A footer link breaks every page but is one problem, located in the template part.
	$created['footer'] = staticberg_source_test_insert(
		array(
			'post_type'    => 'wp_template_part',
			'post_name'    => 'footer',
			'post_title'   => 'Footer',
			'post_content' => '<!-- wp:paragraph --><p><a href="' . esc_url( home_url( '/seed-swap/' ) ) . '">Seed swap</a></p><!-- /wp:paragraph -->',
		)
	);
	wp_set_object_terms( $created['footer'], get_stylesheet(), 'wp_theme' );
	wp_set_object_terms( $created['footer'], 'footer', 'wp_template_part_area' );
	staticberg_dashboard_test_start_code();
	staticberg_dashboard_test_run();
	$problems = staticberg_dashboard_test_rest( 'GET', '/build' )->get_data()['job']['problems'];
	$broken   = array_values( array_filter( $problems, static fn( array $problem ): bool => 'must_fix' === $problem['category'] ) );
	staticberg_source_test_assert( 1 === count( $broken ) && $broken[0]['pageCount'] > 2 && str_contains( $broken[0]['title'], 'Footer' ) && str_contains( $broken[0]['editUrl'], 'site-editor' ), 'One footer link must be one problem in the footer: ' . wp_json_encode( $broken ) );
	wp_delete_post( $created['footer'], true );

	// A step that keeps dying, and a build nobody advances, both end.
	staticberg_dashboard_test_start_code();
	$build_id          = $store->job()['id'];
	$state             = $store->read_state( $build_id );
	$state['attempts'] = 3;
	$store->write_state( $build_id, $state );
	staticberg_source_test_assert( 'step_failed' === $builds->advance()['errorCode'] && ! is_dir( $store->job_directory( $build_id ) ), 'A step that failed three times must end the build.' );
	staticberg_dashboard_test_start_code();
	$job              = $store->job();
	$job['updatedAt'] = time() - 2 * DAY_IN_SECONDS;
	$store->save_job( $job );
	staticberg_source_test_assert( 'abandoned' === $builds->status()['errorCode'] && ! is_dir( $store->job_directory( $job['id'] ) ), 'An abandoned build must be removed.' );

	// WP-Cron finishes a build without any progress request, and the new ZIP replaces the old one.
	staticberg_dashboard_test_start_code();
	$build_id = $store->job()['id'];
	BuildScheduler::get_instance()->schedule( $build_id );
	$runs = 0;
	while ( $runs++ < 20 && 'running' === $store->job()['status'] ) {
		do_action( BuildScheduler::HOOK, $build_id );
	}
	staticberg_source_test_assert( 'succeeded' === $store->job()['status'] && false === wp_next_scheduled( BuildScheduler::HOOK, array( $build_id ) ), 'WP-Cron must finish the build and stop.' );
	staticberg_source_test_assert( array( $store->archive_path( $build_id ) ) === glob( PrivateDirectory::path() . '/builds/*.zip' ), 'Only the latest successful build may be kept.' );

	// The source tab asks about the theme only until it is recorded.
	delete_option( 'staticberg_themes' );
	$source = staticberg_dashboard_test_rest( 'GET', '/source' )->get_data();
	staticberg_source_test_assert( $source['theme']['needed'] && null === $source['theme']['recorded'] && null === $source['download'] && null === $source['summary'] && str_contains( $source['workflow'], 'yashjawale/staticberg@' ), 'A new site must be asked about its theme and offered the workflow.' );
	$response = staticberg_dashboard_test_rest(
		'POST',
		'/source',
		array(
			'theme' => array(
				'source'     => 'github',
				'repository' => 'https://github.com/owner/name',
				'release'    => 'v1$(id)',
			),
		)
	);
	staticberg_source_test_assert( 422 === $response->get_status() && null === SourceStore::get_instance()->source_path(), 'An unsafe release name must be refused.' );
	$response = staticberg_dashboard_test_rest( 'POST', '/source', array( 'theme' => array( 'source' => 'wordpress.org' ) ) );
	staticberg_source_test_assert( 200 === $response->get_status() && $response->get_data()['summary']['pages'] >= 1, 'The export must succeed: ' . wp_json_encode( $response->get_data() ) );
	staticberg_source_test_assert( ! $response->get_data()['theme']['needed'] && 'wordpress.org' === $response->get_data()['theme']['recorded']['source'], 'A recorded theme must be shown rather than asked about again.' );
	// Opening the tab again must not lose what the export reported.
	staticberg_source_test_assert( staticberg_dashboard_test_rest( 'GET', '/source' )->get_data()['summary'] === $response->get_data()['summary'], 'The counts and warnings must be kept with the download.' );

	// The download holds what a CLI export of the same site writes.
	$zip = new ZipArchive();
	staticberg_source_test_assert( true === $zip->open( SourceStore::get_instance()->source_path() ) && $zip->extractTo( $scratch . '/source-admin' ), 'The source ZIP must open.' );
	$zip->close();
	$result = WP_CLI::runcommand(
		'--user=admin staticberg export --output=' . escapeshellarg( $scratch . '/source-cli' ),
		array(
			'return'     => 'all',
			'exit_error' => false,
		)
	);
	staticberg_source_test_assert( 0 === $result->return_code, 'The CLI export failed: ' . $result->stderr . $result->stdout );
	staticberg_source_test_assert( staticberg_source_test_hashes( $scratch . '/source-cli' ) === staticberg_source_test_hashes( $scratch . '/source-admin' ), 'The downloaded source must equal a CLI export.' );
	staticberg_source_test_assert( 401 === wp_remote_retrieve_response_code( staticberg_dashboard_test_http( '/source/download', array(), $cookies ) ), 'A login cookie without a nonce must not download the source.' );
	$response = staticberg_dashboard_test_http( '/source/download', array( '_wpnonce' => $nonce ), $cookies );
	staticberg_source_test_assert( SourceFilesystem::read_file( SourceStore::get_instance()->source_path() ) === wp_remote_retrieve_body( $response ), 'An administrator must download the source.' );
	// A second export needs no theme and replaces the first.
	staticberg_source_test_assert( 200 === staticberg_dashboard_test_rest( 'POST', '/source' )->get_status() && 1 === count( glob( PrivateDirectory::path() . '/source/*.zip' ) ) && 1 === count( glob( PrivateDirectory::path() . '/source/*.json' ) ), 'Only the latest source and its summary may be kept.' );

	// Uninstalling removes the private directory and records.
	$directory = PrivateDirectory::path();
	$store->remove_all();
	staticberg_source_test_assert( ! is_dir( $directory ) && false === get_option( BuildStore::LAST_OPTION ) && false === get_option( BuildStore::JOB_OPTION ), 'Uninstall must remove the stored builds.' );
} finally {
	remove_filter( 'pre_http_request', $block_spawn, 10 );
	delete_transient( 'doing_cron' );
	BuildLock::get_instance()->release();
	BuildScheduler::get_instance()->unschedule();
	$store->remove_all();
	foreach ( $created as $created_id ) {
		wp_delete_post( $created_id, true );
	}
	if ( is_int( $user ) && $user > 0 ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $user );
	}
	$session->destroy_all();
	SourceFilesystem::remove_tree( $scratch );
}

WP_CLI::success( 'Background build and REST checks passed.' );
