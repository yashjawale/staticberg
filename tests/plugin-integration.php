<?php
/**
 * Rebuilds a site that relies on plugins, inside the disposable wp-env site.
 *
 * Run with `npm run test:plugin`. Package downloads and tag lookups are served from fixtures built here by a
 * must-use plugin, so that web requests and child processes get them too, and never from WordPress.org or
 * GitHub. The script deletes content like the source integration test, and installs and removes plugins named
 * `staticberg-test-blocks` and `staticberg-test-addon`.
 *
 * @package Staticberg\Tests
 */

use Staticberg\Build\BuildStore;
use Staticberg\Build\SiteSnapshot;
use Staticberg\Source\PluginInstaller;
use Staticberg\Source\SitePlugins;
use Staticberg\Source\SourceArchive;
use Staticberg\Source\SourceExporter;
use Staticberg\Source\SourceException;
use Staticberg\Source\SourceFilesystem;

require_once __DIR__ . '/integration-helpers.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

const STATICBERG_TEST_BLOCKS        = 'staticberg-test-blocks';
const STATICBERG_TEST_ADDON         = 'staticberg-test-addon';
const STATICBERG_TEST_PLUGIN_COMMIT = '0123456789abcdef0123456789abcdef01234567';
const STATICBERG_TEST_NEXT_COMMIT   = '89abcdef0123456789abcdef0123456789abcdef';
const STATICBERG_TEST_BROKEN_COMMIT = 'fedcba9876543210fedcba9876543210fedcba98';

/**
 * Provides the files of a plugin with a dynamic block and a stylesheet of its own.
 *
 * @param string $version Version header.
 * @return array<string, string> Plugin-relative path => contents.
 */
function staticberg_plugin_test_blocks( string $version = '1.0.0' ): array {
	return array(
		STATICBERG_TEST_BLOCKS . '.php' => "<?php\n/**\n * Plugin Name: Staticberg Test Blocks\n * Version: {$version}\n */\n"
			. "add_action( 'init', static function () { register_block_type( 'staticberg-test/stamp', array( 'render_callback' => static fn() => '<p class=\"staticberg-test-stamp\">Stamped by the test plugin</p>' ) ); } );\n"
			. "add_action( 'wp_enqueue_scripts', static function () { wp_enqueue_style( 'staticberg-test-stamp', plugins_url( 'stamp.css', __FILE__ ), array(), '1' ); } );\n",
		'stamp.css'                     => ".staticberg-test-stamp { font-weight: bold; }\n",
	);
}

/**
 * Provides the files of a plugin that needs the blocks plugin, and sorts before it.
 *
 * @return array<string, string> Plugin-relative path => contents.
 */
function staticberg_plugin_test_addon(): array {
	return array(
		'addon.php' => "<?php\n/**\n * Plugin Name: Staticberg Test Addon\n * Version: 2.0\n * Requires Plugins: " . STATICBERG_TEST_BLOCKS . "\n */\n"
			. "add_filter( 'render_block_staticberg-test/stamp', static fn( \$html ) => \$html . '<p>Added by the test addon</p>' );\n",
	);
}

/**
 * Builds a ZIP package whose entries all sit under one wrapper directory.
 *
 * @param string                $zip_path New ZIP.
 * @param string                $wrapper  Wrapper directory name.
 * @param array<string, string> $files    Path inside the wrapper => contents.
 */
function staticberg_plugin_test_package( string $zip_path, string $wrapper, array $files ): void {
	$zip = new ZipArchive();
	staticberg_source_test_assert( true === $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'Could not create a fixture package.' );
	foreach ( $files as $relative => $contents ) {
		$zip->addFromString( $wrapper . '/' . $relative, $contents );
	}
	$zip->close();
}

/**
 * Deactivates and deletes the test plugins and forgets where they came from.
 */
function staticberg_plugin_test_remove(): void {
	foreach ( array( STATICBERG_TEST_ADDON, STATICBERG_TEST_BLOCKS ) as $slug ) {
		wp_cache_flush();
		$file = ( new SitePlugins() )->main_file( $slug );
		if ( '' !== $file ) {
			deactivate_plugins( $file, true );
		}
		SourceFilesystem::remove_tree( WP_PLUGIN_DIR . '/' . $slug );
	}
	delete_option( SitePlugins::OPTION );
	delete_site_transient( 'update_plugins' );
	wp_clean_plugins_cache( false );
}

/**
 * Runs something that may be refused and returns the failure code, or '' on success.
 *
 * @param Closure $operation What to run.
 * @return string Error code and message joined by `|`.
 */
function staticberg_plugin_test_code( Closure $operation ): string {
	try {
		$operation();
	} catch ( SourceException $exception ) {
		return $exception->get_error_code() . '|' . $exception->getMessage();
	}

	return '';
}

/**
 * Exports the site and reads back the declared plugins.
 *
 * @param string $output New source directory.
 * @return array{plugins: array<int, array<string, string>>, warnings: string} Declarations, and all warnings as one text.
 */
function staticberg_plugin_test_export( string $output ): array {
	wp_cache_flush();
	wp_clean_plugins_cache( false );
	// Saying where the theme comes from keeps its warning out of the ones about plugins.
	$summary = ( new SourceExporter() )->export( $output, array( 'source' => 'wordpress.org' ), 'https://example.org/project/' ); // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- The source format's literal identifier, not prose.
	$site    = json_decode( SourceFilesystem::read_file( $output . '/.staticberg/site.json' ), true );

	return array(
		'plugins'  => $site['plugins'] ?? array(),
		'warnings' => implode( ' ', $summary['warnings'] ),
	);
}

/**
 * Tells whether nothing of the test plugins, or of an unfinished install, is on disk.
 *
 * @return bool True for a clean plugins directory.
 */
function staticberg_plugin_test_is_clean(): bool {
	return array() === array_merge( (array) glob( WP_PLUGIN_DIR . '/staticberg-test-*' ), (array) glob( WP_PLUGIN_DIR . '/.staticberg-plugin-*' ) );
}

// Under wp-content rather than the temporary directory, which the web server's container does not share.
$staticberg_tmp  = WP_CONTENT_DIR . '/staticberg-plugin-test-' . bin2hex( random_bytes( 6 ) );
$staticberg_mock = WPMU_PLUGIN_DIR . '/staticberg-plugin-test-' . bin2hex( random_bytes( 6 ) ) . '.php';
$failures        = array();

try {
	staticberg_source_test_assert( current_user_can( 'install_plugins' ), 'Run this test as an administrator (--user=admin).' );
	staticberg_source_test_assert( '/%postname%/' === get_option( 'permalink_structure' ), 'Run `npm run test:plugin`, which enables /%postname%/ permalinks first.' );
	staticberg_plugin_test_remove();
	staticberg_source_test_wipe();
	SourceFilesystem::make_directory( $staticberg_tmp );

	$org_url = 'https://downloads.wordpress.org/plugin/' . STATICBERG_TEST_BLOCKS . '.1.0.0.zip';
	$git_url = 'https://codeload.github.com/example/addon/zip/' . STATICBERG_TEST_PLUGIN_COMMIT;
	staticberg_plugin_test_package( $staticberg_tmp . '/org.zip', STATICBERG_TEST_BLOCKS, staticberg_plugin_test_blocks() );
	// A repository holds more than the plugin, including files that must never be installed.
	$repository = array(
		'README.md'   => 'Not part of the plugin.',
		'plugin/.env' => 'SECRET=1',
	);
	foreach ( staticberg_plugin_test_addon() as $relative => $contents ) {
		$repository[ 'plugin/' . $relative ] = $contents;
	}
	staticberg_plugin_test_package( $staticberg_tmp . '/git.zip', 'addon-' . STATICBERG_TEST_PLUGIN_COMMIT, $repository );
	$packages = array(
		$org_url => $staticberg_tmp . '/org.zip',
		$git_url => $staticberg_tmp . '/git.zip',
	);
	// The next release keeps its version header, so only the commit tells it apart.
	$next = array( 'plugin/extra.php' => "<?php\n// New in v2.1.\n" );
	foreach ( staticberg_plugin_test_addon() as $relative => $contents ) {
		$next[ 'plugin/' . $relative ] = $contents;
	}
	$broken                     = $next;
	$broken['plugin/addon.php'] = str_replace( 'Version: 2.0', "Version: 3.0\n * Requires PHP: 99.0", $next['plugin/addon.php'] );
	foreach ( array(
		STATICBERG_TEST_NEXT_COMMIT   => $next,
		STATICBERG_TEST_BROKEN_COMMIT => $broken,
	) as $commit => $files_of_commit ) {
		staticberg_plugin_test_package( $staticberg_tmp . '/' . $commit . '.zip', 'addon-' . $commit, $files_of_commit );
		$packages[ 'https://codeload.github.com/example/addon/zip/' . $commit ] = $staticberg_tmp . '/' . $commit . '.zip';
	}
	$answers = array(
		'commits/refs/tags/v2.0'  => STATICBERG_TEST_PLUGIN_COMMIT,
		'commits/refs/tags/v2.1'  => STATICBERG_TEST_NEXT_COMMIT,
		'git/matching-refs/tags/' => '[{"ref":"refs/tags/v2.0"},{"ref":"refs/tags/v2.1"}]',
	);
	$mock    = "<?php\nadd_filter( 'pre_http_request', static function ( \$response, \$args, \$url ) {\n"
		. "\t\$packages = " . var_export( $packages, true ) . ";\n" // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Writes the fixture list into the generated test plugin.
		. "\t\$answers = " . var_export( $answers, true ) . ";\n" // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Writes the fixture answers into the generated test plugin.
		. "\t\$asked = str_replace( 'https://api.github.com/repos/example/addon/', '', \$url );\n"
		. "\tif ( isset( \$answers[ \$asked ] ) ) {\n"
		. "\t\treturn array( 'headers' => array(), 'body' => \$answers[ \$asked ], 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );\n\t}\n"
		. "\tif ( ! preg_match( '#^https://(downloads\\.wordpress\\.org/plugin|codeload\\.github\\.com|api\\.github\\.com)/#', \$url ) ) {\n\t\treturn \$response;\n\t}\n" // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- A host name in a pattern, not prose.
		. "\tif ( ! isset( \$packages[ \$url ] ) ) {\n\t\treturn new WP_Error( 'http_request_failed', 'No fixture package for ' . \$url );\n\t}\n"
		. "\tcopy( \$packages[ \$url ], \$args['filename'] );\n"
		. "\treturn array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => \$args['filename'] );\n}, 10, 3 );\n";
	SourceFilesystem::write_file( $staticberg_mock, $mock );
	require $staticberg_mock;

	$installer  = new PluginInstaller();
	$repo_url   = 'https://github.com/example/addon';
	$repository = static fn( bool $confirmed, string $subdirectory = 'plugin' ) => $installer->install_repository( $repo_url, STATICBERG_TEST_PLUGIN_COMMIT, $subdirectory, STATICBERG_TEST_ADDON, $confirmed, 'v2.0' );

	// Added by hand, as the Plugins screen would, before anything is activated: WordPress reads plugin
	// requirements once per process, so a plugin appearing later would be unknown to it.
	foreach ( staticberg_plugin_test_blocks() as $relative => $contents ) {
		SourceFilesystem::write_file( WP_PLUGIN_DIR . '/' . STATICBERG_TEST_BLOCKS . '/' . $relative, $contents );
	}
	wp_clean_plugins_cache( false );

	// Nothing is installed without consent, and nothing is left of what is not a plugin or cannot run.
	$only_blocks = static fn(): bool => array( WP_PLUGIN_DIR . '/' . STATICBERG_TEST_BLOCKS ) === array_merge( (array) glob( WP_PLUGIN_DIR . '/staticberg-test-*' ), (array) glob( WP_PLUGIN_DIR . '/.staticberg-plugin-*' ) );
	$result      = staticberg_plugin_test_code( static fn() => $repository( false ) );
	staticberg_source_test_assert( str_starts_with( $result, 'confirmation_required|' ) && $only_blocks(), 'An unconfirmed install was not refused: ' . $result );
	$result = staticberg_plugin_test_code( static fn() => $repository( true, '' ) );
	staticberg_source_test_assert( str_starts_with( $result, 'plugin_install_failed|' ) && $only_blocks(), 'A package without a plugin was not refused: ' . $result );
	$result = staticberg_plugin_test_code( static fn() => $repository( true ) );
	staticberg_source_test_assert( str_starts_with( $result, 'plugin_install_failed|' ) && $only_blocks(), 'A plugin without its required plugin was not refused: ' . $result );
	staticberg_source_test_assert( false === get_option( SitePlugins::OPTION ), 'A refused install recorded a plugin.' );

	// Site A: the hand-added plugin, and one installed from GitHub.
	wp_clean_plugins_cache( false );
	$blocks_file = STATICBERG_TEST_BLOCKS . '/' . STATICBERG_TEST_BLOCKS . '.php';
	$addon_file  = STATICBERG_TEST_ADDON . '/addon.php';
	staticberg_source_test_assert( null === activate_plugin( $blocks_file ), 'The blocks plugin did not activate.' );
	$repository( true );
	staticberg_source_test_assert( is_plugin_active( $addon_file ), 'The GitHub plugin is not active.' );
	staticberg_source_test_assert( ! file_exists( WP_PLUGIN_DIR . '/' . STATICBERG_TEST_ADDON . '/.env' ) && ! file_exists( WP_PLUGIN_DIR . '/' . STATICBERG_TEST_ADDON . '/README.md' ), 'Files outside the plugin were installed.' );

	$addon_declaration  = array(
		'source'       => 'git',
		'slug'         => STATICBERG_TEST_ADDON,
		'repository'   => $repo_url,
		'ref'          => 'v2.0',
		'commit'       => STATICBERG_TEST_PLUGIN_COMMIT,
		'subdirectory' => 'plugin',
	);
	$blocks_declaration = array(
		'source'  => 'wordpress.org', // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- The source format's literal identifier, not prose.
		'slug'    => STATICBERG_TEST_BLOCKS,
		'version' => '1.0.0',
	);

	// Where a hand-added plugin comes from depends on what WordPress's update check has seen.
	$export = staticberg_plugin_test_export( $staticberg_tmp . '/unchecked' );
	staticberg_source_test_assert( array( $addon_declaration, $blocks_declaration ) === $export['plugins'], 'Unexpected declarations: ' . wp_json_encode( $export['plugins'] ) );
	staticberg_source_test_assert( str_contains( $export['warnings'], 'has not checked' ), 'An assumed origin must be reported: ' . $export['warnings'] );
	set_site_transient( 'update_plugins', (object) array( 'checked' => array( $blocks_file => '1.0.0' ) ) );
	$export = staticberg_plugin_test_export( $staticberg_tmp . '/unlisted' );
	staticberg_source_test_assert( array( $addon_declaration ) === $export['plugins'] && str_contains( $export['warnings'], 'cannot be pinned' ), 'A plugin outside the directory must be left out and reported: ' . $export['warnings'] );
	set_site_transient(
		'update_plugins',
		(object) array(
			'checked'   => array( $blocks_file => '1.0.0' ),
			'no_update' => array( $blocks_file => (object) array( 'id' => 'w.org/plugins/' . STATICBERG_TEST_BLOCKS ) ),
		)
	);
	staticberg_source_test_insert(
		array(
			'post_title'   => 'Stamped post',
			'post_name'    => 'stamped-post',
			'post_content' => '<!-- wp:staticberg-test/stamp /-->',
		)
	);
	$export = staticberg_plugin_test_export( $staticberg_tmp . '/source' );
	staticberg_source_test_assert( array( $addon_declaration, $blocks_declaration ) === $export['plugins'] && '' === $export['warnings'], 'Listed plugins must export without warnings: ' . $export['warnings'] );
	$files   = staticberg_source_test_hashes( $staticberg_tmp . '/source' );
	$build_a = staticberg_source_test_build( $staticberg_tmp . '/build-a' );
	$stamped = $build_a['stamped-post/index.html'] ?? '';
	staticberg_source_test_assert( str_contains( $stamped, 'Stamped by the test plugin' ) && str_contains( $stamped, 'Added by the test addon' ), 'The plugins did not change the built page.' );
	staticberg_source_test_assert( isset( $build_a[ 'wp-content/plugins/' . STATICBERG_TEST_BLOCKS . '/stamp.css' ] ), 'The plugin stylesheet was not built.' );

	// Site B: without the plugins. Import refuses and installs nothing by itself.
	staticberg_plugin_test_remove();
	staticberg_source_test_wipe();
	$result = staticberg_source_test_import_code( $staticberg_tmp . '/source' );
	staticberg_source_test_assert( str_starts_with( $result, 'plugin_mismatch|' ) && staticberg_plugin_test_is_clean(), 'Import without the plugins was not refused: ' . $result );
	$result = staticberg_plugin_test_code( static fn() => $installer->install_source( $staticberg_tmp . '/source' ) );
	staticberg_source_test_assert( str_starts_with( $result, 'confirmation_required|' ) && staticberg_plugin_test_is_clean(), 'Installing ran without confirmation: ' . $result );
	$outcome = $installer->install_source( $staticberg_tmp . '/source', true );
	staticberg_source_test_assert( array( true, true ) === array_column( $outcome, 'installed' ) && is_plugin_active( $addon_file ) && is_plugin_active( $blocks_file ), 'Both plugins must be installed and active.' );
	$result = staticberg_source_test_import_code( $staticberg_tmp . '/source' );
	staticberg_source_test_assert( '' === $result, 'Import after installing failed: ' . $result );
	$export = staticberg_plugin_test_export( $staticberg_tmp . '/again' );
	staticberg_source_test_assert( staticberg_source_test_hashes( $staticberg_tmp . '/again' ) === $files, 'Re-exporting changed the source.' );
	staticberg_source_test_assert_same_build( $build_a, staticberg_source_test_build( $staticberg_tmp . '/build-b' ) );
	$outcome = $installer->install_source( $staticberg_tmp . '/source' );
	staticberg_source_test_assert( array( false, false ) === array_column( $outcome, 'activated' ), 'Installing again must change nothing and need no confirmation.' );

	// WordPress must not offer to replace a GitHub plugin with its own plugin of that name.
	set_site_transient( 'update_plugins', (object) array( 'response' => array( $addon_file => (object) array( 'new_version' => '9' ) ) ) );
	staticberg_source_test_assert( array() === get_site_transient( 'update_plugins' )->response, 'An update offer for a GitHub plugin was not hidden.' );
	delete_site_transient( 'update_plugins' );

	// ci-build installs the declared plugins in a new site and builds with them.
	staticberg_plugin_test_remove();
	staticberg_source_test_wipe();
	$run = WP_CLI::runcommand(
		'--user=admin staticberg ci-build --source=' . escapeshellarg( $staticberg_tmp . '/source' ) . ' --output=' . escapeshellarg( $staticberg_tmp . '/ci' ) . ' --yes',
		array(
			'launch'     => true,
			'return'     => 'all',
			'exit_error' => false,
		)
	);
	staticberg_source_test_assert( 0 === $run->return_code, 'ci-build failed: ' . $run->stderr . $run->stdout );
	staticberg_source_test_assert( str_contains( SourceFilesystem::read_file( $staticberg_tmp . '/ci/stamped-post/index.html' ), 'Added by the test addon' ), 'ci-build did not build with the plugins.' );
	wp_cache_flush();

	// The dashboard asks for consent to the plugins before changing anything.
	staticberg_plugin_test_remove();
	staticberg_source_test_wipe();
	$admin                       = get_current_user_id();
	$expires                     = time() + HOUR_IN_SECONDS;
	$cookie                      = wp_generate_auth_cookie( $admin, $expires, 'logged_in', WP_Session_Tokens::get_instance( $admin )->create( $expires ) );
	$_COOKIE[ LOGGED_IN_COOKIE ] = $cookie;
	$login                       = array(
		'cookie' => $cookie,
		'nonce'  => wp_create_nonce( 'wp_rest' ),
	);
	SourceArchive::create( $staticberg_tmp . '/source', $staticberg_tmp . '/source.zip' );
	BuildStore::get_instance()->remove_all();
	list( $answered, $upload ) = staticberg_import_test_http( 'POST', '/upload', $login, array( 'file' => $staticberg_tmp . '/source.zip' ) );
	staticberg_source_test_assert( 200 === $answered && array( 'install', 'install' ) === array_column( $upload['plugins'], 'change' ), 'The upload must describe its plugins: ' . wp_json_encode( $upload ) );
	list( $answered, $result ) = staticberg_import_test_http( 'POST', '/theme', $login, array( 'id' => $upload['id'] ) );
	staticberg_source_test_assert( 409 === $answered && 'staticberg_confirmation_required' === $result['code'] && staticberg_plugin_test_is_clean(), 'Plugins need consent: ' . wp_json_encode( $result ) );
	list( $answered, $result ) = staticberg_import_test_http(
		'POST',
		'/theme',
		$login,
		array(
			'id'             => $upload['id'],
			'confirmPlugins' => true,
		)
	);
	staticberg_source_test_assert( 200 === $answered, 'Installing the plugins from the dashboard failed: ' . wp_json_encode( $result ) );
	list( $answered, $result ) = staticberg_import_test_http( 'POST', '', $login, array( 'id' => $upload['id'] ) );
	staticberg_source_test_assert( 200 === $answered, 'Importing after installing the plugins failed: ' . wp_json_encode( $result ) );
	BuildStore::get_instance()->remove_all();

	// A different installed plugin is never replaced, and an edited GitHub plugin is left out of source.
	wp_cache_flush();
	foreach ( staticberg_plugin_test_blocks( '9.9.9' ) as $relative => $contents ) {
		SourceFilesystem::write_file( WP_PLUGIN_DIR . '/' . STATICBERG_TEST_BLOCKS . '/' . $relative, $contents );
	}
	$result = staticberg_plugin_test_code( static fn() => $installer->install_source( $staticberg_tmp . '/source', true ) );
	staticberg_source_test_assert( str_starts_with( $result, 'plugin_conflict|' ), 'Another version was not refused: ' . $result );
	SourceFilesystem::write_file( WP_PLUGIN_DIR . '/' . STATICBERG_TEST_ADDON . '/notes.txt', 'Edited here.' );
	$export = staticberg_plugin_test_export( $staticberg_tmp . '/edited' );
	staticberg_source_test_assert( array( STATICBERG_TEST_BLOCKS ) === array_column( $export['plugins'], 'slug' ) && str_contains( $export['warnings'], 'have changed' ), 'An edited plugin must be left out and reported: ' . $export['warnings'] );
	$result = staticberg_plugin_test_code( static fn() => $repository( true ) );
	staticberg_source_test_assert( str_starts_with( $result, 'plugin_conflict|' ), 'An edited plugin was accepted as the commit: ' . $result );

	// The dashboard installs a plugin by tag, for administrators who confirm.
	staticberg_plugin_test_remove();
	foreach ( staticberg_plugin_test_blocks() as $relative => $contents ) {
		SourceFilesystem::write_file( WP_PLUGIN_DIR . '/' . STATICBERG_TEST_BLOCKS . '/' . $relative, $contents );
	}
	wp_clean_plugins_cache( false );
	activate_plugin( $blocks_file );
	$request = new WP_REST_Request( 'POST', '/staticberg/v1/plugins' );
	$request->set_body_params(
		array(
			// Addresses copied from a browser can end in a slash.
			'repository'   => $repo_url . '/',
			'ref'          => 'v2.0',
			'subdirectory' => '/plugin/',
		)
	);
	$response = rest_do_request( $request );
	staticberg_source_test_assert( 422 === $response->get_status() && 'staticberg_confirmation_required' === $response->get_data()['code'], 'The endpoint needs consent: ' . wp_json_encode( $response->get_data() ) );
	$request->set_param( 'confirm', true );
	$response = rest_do_request( $request );
	staticberg_source_test_assert( 200 === $response->get_status() && 'plugin' === $response->get_data()['slug'], 'The endpoint did not install: ' . wp_json_encode( $response->get_data() ) );
	staticberg_source_test_assert( 'v2.0' === get_option( SitePlugins::OPTION )['plugin']['plugin']['ref'], 'The tag was not recorded.' );
	staticberg_source_test_assert( get_option( SitePlugins::OPTION )['plugin']['plugin']['repository'] === $repo_url, 'The trailing slash was recorded.' );
	// A newer tag is offered, installed after confirmation, and marks the last build out of date.
	delete_transient( 'staticberg_plugin_update_plugin' );
	$response = rest_do_request( new WP_REST_Request( 'GET', '/staticberg/v1/plugin-updates' ) );
	$offered  = $response->get_data()['updates'];
	staticberg_source_test_assert( array( 'v2.1' ) === array_column( $offered, 'latest' ) && array( STATICBERG_TEST_NEXT_COMMIT ) === array_column( $offered, 'commit' ), 'The newer tag was not offered: ' . wp_json_encode( $response->get_data() ) );
	$snapshot                  = ( new SiteSnapshot() )->take()['plugins']['hash'];
	$update                    = static function ( string $commit ): array {
		$request = new WP_REST_Request( 'POST', '/staticberg/v1/plugin-updates' );
		$request->set_body_params(
			array(
				'slug'   => 'plugin',
				'ref'    => 'v2.1',
				'commit' => $commit,
			)
		);
		$response = rest_do_request( $request );

		return array( $response->get_status(), (array) $response->get_data() );
	};
	list( $answered, $result ) = $update( STATICBERG_TEST_BROKEN_COMMIT );
	staticberg_source_test_assert( 422 === $answered && 'staticberg_ref_moved' === $result['code'], 'Only the tag’s own commit may be installed: ' . wp_json_encode( $result ) );
	SourceFilesystem::write_file( WP_PLUGIN_DIR . '/plugin/.git/HEAD', 'ref: refs/heads/main' );
	list( $answered, $result ) = $update( STATICBERG_TEST_NEXT_COMMIT );
	staticberg_source_test_assert( 422 === $answered && 'staticberg_plugin_conflict' === $result['code'] && file_exists( WP_PLUGIN_DIR . '/plugin/.git/HEAD' ), 'A Git checkout was not protected: ' . wp_json_encode( $result ) );
	SourceFilesystem::remove_tree( WP_PLUGIN_DIR . '/plugin/.git' );
	list( $answered, $result ) = $update( STATICBERG_TEST_NEXT_COMMIT );
	staticberg_source_test_assert( 200 === $answered && file_exists( WP_PLUGIN_DIR . '/plugin/extra.php' ) && is_plugin_active( 'plugin/addon.php' ), 'The update was not installed: ' . wp_json_encode( $result ) );
	$record = get_option( SitePlugins::OPTION )['plugin']['plugin'];
	staticberg_source_test_assert( 'v2.1' === $record['ref'] && STATICBERG_TEST_NEXT_COMMIT === $record['commit'], 'The update was not recorded.' );
	staticberg_source_test_assert( ( new SiteSnapshot() )->take()['plugins']['hash'] !== $snapshot, 'The same version at another commit must count as a change.' );
	staticberg_source_test_assert( array() === rest_do_request( new WP_REST_Request( 'GET', '/staticberg/v1/plugin-updates' ) )->get_data()['updates'], 'An update was still offered afterwards.' );

	// A release that cannot run here is rolled back.
	$result = staticberg_plugin_test_code( static fn() => $installer->install_repository( $repo_url, STATICBERG_TEST_BROKEN_COMMIT, 'plugin', 'plugin', true, '', true ) );
	staticberg_source_test_assert( str_starts_with( $result, 'plugin_install_failed|' ) && str_contains( SourceFilesystem::read_file( WP_PLUGIN_DIR . '/plugin/addon.php' ), 'Version: 2.0' ), 'A plugin that cannot run replaced the old one: ' . $result );
	staticberg_source_test_assert( array() === (array) glob( WP_PLUGIN_DIR . '/.staticberg-plugin-*' ), 'A rolled back update left files behind.' );
	$outcome = $installer->install_repository( $repo_url, STATICBERG_TEST_PLUGIN_COMMIT, 'plugin', 'plugin', true, 'v2.0', true );
	staticberg_source_test_assert( $outcome['replaced'] && ! file_exists( WP_PLUGIN_DIR . '/plugin/extra.php' ), 'Replacing from the command line failed.' );

	// Deleting a plugin in WordPress forgets where it came from.
	deactivate_plugins( 'plugin/addon.php', true );
	delete_plugins( array( 'plugin/addon.php' ) );
	staticberg_source_test_assert( ! isset( get_option( SitePlugins::OPTION )['plugin'] ), 'A deleted plugin kept its record.' );
	wp_set_current_user( 0 );
	staticberg_source_test_assert( 401 === rest_do_request( $request )->get_status(), 'The endpoint must refuse visitors.' );
	wp_set_current_user( $admin );
} catch ( Throwable $failure ) {
	$failures[] = $failure->getMessage();
} finally {
	wp_delete_file( $staticberg_mock );
	deactivate_plugins( 'plugin/addon.php', true );
	SourceFilesystem::remove_tree( WP_PLUGIN_DIR . '/plugin' );
	staticberg_plugin_test_remove();
	SourceFilesystem::remove_tree( $staticberg_tmp );
	staticberg_source_test_wipe();
}

if ( array() !== $failures ) {
	WP_CLI::error( 'Plugin integration failed: ' . implode( ' | ', $failures ) );
}
WP_CLI::success( 'Plugin integration passed.' );
