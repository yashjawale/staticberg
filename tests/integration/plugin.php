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
use Staticberg\Source\GitHubUpdates;
use Staticberg\Source\PluginInstaller;
use Staticberg\Source\SitePlugins;
use Staticberg\Source\SourceArchive;
use Staticberg\Source\SourceExporter;
use Staticberg\Source\SourceException;
use Staticberg\Source\SourceFilesystem;

require_once __DIR__ . '/helpers.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/update.php';

const STATICBERG_TEST_BLOCKS = 'staticberg-test-blocks';
const STATICBERG_TEST_ADDON  = 'staticberg-test-addon';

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
	staticberg_test_package( $staticberg_tmp . '/org.zip', STATICBERG_TEST_BLOCKS, staticberg_plugin_test_blocks() );
	$addon = staticberg_plugin_test_addon();
	// The next release keeps its version header, so only the file tells it apart.
	$next                = array( 'extra.php' => "<?php\n// New in v2.1.\n" ) + $addon;
	$broken              = $next;
	$broken['addon.php'] = str_replace( 'Version: 2.0', "Version: 3.0\n * Requires PHP: 99.0", $next['addon.php'] );
	$packages            = array( $org_url => $staticberg_tmp . '/org.zip' );
	$answers             = array();
	$releases            = array();
	foreach ( array(
		// Hidden files must never be installed.
		'v2.0' => array( '.env' => 'SECRET=1' ) + $addon,
		'v2.1' => $next,
		'v3.0' => $broken,
		'v0.1' => array( 'README.md' => 'Not a plugin.' ),
	) as $release_tag => $files_of_release ) {
		staticberg_test_package( $staticberg_tmp . '/' . $release_tag . '.zip', STATICBERG_TEST_ADDON, $files_of_release );
		$packages[ 'https://github.com/example/addon/releases/download/' . $release_tag . '/addon.zip' ] = $staticberg_tmp . '/' . $release_tag . '.zip';

		$releases[ $release_tag ]                   = array(
			'tag_name' => $release_tag,
			'assets'   => array(
				array(
					'name'  => 'addon.zip',
					'id'    => count( $releases ) + 1,
					'state' => 'uploaded',
				),
			),
		);
		$answers[ 'releases/tags/' . $release_tag ] = wp_json_encode( $releases[ $release_tag ] );
	}
	// v3.0 is left out of the list, so that only installing it by name reaches the release that cannot run.
	$answers['releases?per_page=100'] = wp_json_encode( array( $releases['v2.1'], $releases['v2.0'] ) );
	$mock                             = "<?php\nadd_filter( 'pre_http_request', static function ( \$response, \$args, \$url ) {\n"
		. "\t\$packages = " . var_export( $packages, true ) . ";\n" // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Writes the fixture list into the generated test plugin.
		. "\t\$answers = " . var_export( $answers, true ) . ";\n" // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Writes the fixture answers into the generated test plugin.
		. "\t\$asked = str_replace( 'https://api.github.com/repos/example/addon/', '', \$url );\n"
		// WordPress's installer checks for updates afterwards, which must not reach the network.
		. "\tif ( str_starts_with( \$url, 'https://api.wordpress.org/' ) ) {\n\t\treturn new WP_Error( 'http_request_failed', 'No requests to WordPress.org in tests.' );\n\t}\n"
		. "\tif ( isset( \$answers[ \$asked ] ) ) {\n"
		. "\t\treturn array( 'headers' => array(), 'body' => \$answers[ \$asked ], 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );\n\t}\n"
		. "\tif ( ! preg_match( '#^https://(downloads\\.wordpress\\.org/plugin|github\\.com|api\\.github\\.com)/#', \$url ) ) {\n\t\treturn \$response;\n\t}\n" // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- A host name in a pattern, not prose.
		. "\tif ( ! isset( \$packages[ \$url ] ) ) {\n\t\treturn new WP_Error( 'http_request_failed', 'No fixture package for ' . \$url );\n\t}\n"
		. "\tcopy( \$packages[ \$url ], \$args['filename'] );\n"
		. "\treturn array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => \$args['filename'] );\n}, 10, 3 );\n";
	SourceFilesystem::write_file( $staticberg_mock, $mock );
	require $staticberg_mock;

	$installer  = new PluginInstaller();
	$repo_url   = 'https://github.com/example/addon';
	$repository = static fn( bool $confirmed, string $release = 'v2.0' ) => $installer->install_repository( $repo_url, $release, '', STATICBERG_TEST_ADDON, $confirmed );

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
	$result = staticberg_plugin_test_code( static fn() => $repository( true, 'v0.1' ) );
	staticberg_source_test_assert( str_starts_with( $result, 'plugin_install_failed|' ) && $only_blocks(), 'A package without a plugin was not refused: ' . $result );
	$result = staticberg_plugin_test_code( static fn() => $repository( true ) );
	staticberg_source_test_assert( str_starts_with( $result, 'plugin_install_failed|' ) && $only_blocks(), 'A plugin without its required plugin was not refused: ' . $result );
	staticberg_source_test_assert( ! get_option( SitePlugins::OPTION ), 'A refused install kept a record.' );

	// Site A: the hand-added plugin, and one installed from GitHub.
	wp_clean_plugins_cache( false );
	$blocks_file = STATICBERG_TEST_BLOCKS . '/' . STATICBERG_TEST_BLOCKS . '.php';
	$addon_file  = STATICBERG_TEST_ADDON . '/addon.php';
	staticberg_source_test_assert( null === activate_plugin( $blocks_file ), 'The blocks plugin did not activate.' );
	$repository( true );
	staticberg_source_test_assert( is_plugin_active( $addon_file ), 'The GitHub plugin is not active.' );
	staticberg_source_test_assert( ! file_exists( WP_PLUGIN_DIR . '/' . STATICBERG_TEST_ADDON . '/.env' ), 'Hidden files were installed.' );

	$addon_declaration  = array(
		'source'     => 'github',
		'slug'       => STATICBERG_TEST_ADDON,
		'repository' => $repo_url,
		'release'    => 'v2.0',
		'asset'      => 'addon.zip',
		'sha256'     => hash_file( 'sha256', $staticberg_tmp . '/v2.0.zip' ),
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
	$other = (object) array(
		'response'  => array( $addon_file => (object) array( 'new_version' => '9' ) ),
		'no_update' => array( $addon_file => (object) array( 'id' => 'w.org/plugins/' . STATICBERG_TEST_ADDON ) ),
	);
	$left  = ( new GitHubUpdates( 'plugin' ) )->hide_other_offers( $other );
	staticberg_source_test_assert( array() === $left->response && array() === $left->no_update, 'Another plugin of the same name was not hidden.' );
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

	// A different installed plugin is never replaced.
	wp_cache_flush();
	foreach ( staticberg_plugin_test_blocks( '9.9.9' ) as $relative => $contents ) {
		SourceFilesystem::write_file( WP_PLUGIN_DIR . '/' . STATICBERG_TEST_BLOCKS . '/' . $relative, $contents );
	}
	$result = staticberg_plugin_test_code( static fn() => $installer->install_source( $staticberg_tmp . '/source', true ) );
	staticberg_source_test_assert( str_starts_with( $result, 'plugin_conflict|' ), 'Another version was not refused: ' . $result );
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
			'repository' => $repo_url . '/',
			'release'    => 'v2.0',
		)
	);
	$response = rest_do_request( $request );
	staticberg_source_test_assert( 422 === $response->get_status() && 'staticberg_confirmation_required' === $response->get_data()['code'], 'The endpoint needs consent: ' . wp_json_encode( $response->get_data() ) );
	$request->set_param( 'confirm', true );
	$response = rest_do_request( $request );
	staticberg_source_test_assert( 200 === $response->get_status() && STATICBERG_TEST_ADDON === $response->get_data()['slug'], 'The endpoint did not install: ' . wp_json_encode( $response->get_data() ) );
	$record = get_option( SitePlugins::OPTION )[ STATICBERG_TEST_ADDON ];
	staticberg_source_test_assert( $record === $addon_declaration, 'The release was not recorded: ' . wp_json_encode( $record ) );
	// WordPress's update check finds the newer release, which its Plugins screen describes and installs.
	delete_transient( 'staticberg_plugin_update_' . STATICBERG_TEST_ADDON );
	delete_site_transient( 'update_plugins' );
	wp_update_plugins();
	$offer = get_site_transient( 'update_plugins' )->response[ $addon_file ] ?? null;
	staticberg_source_test_assert( '2.1' === ( $offer->new_version ?? '' ), 'The newer release was not offered: ' . wp_json_encode( $offer ) );
	require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
	$details = plugins_api( 'plugin_information', array( 'slug' => STATICBERG_TEST_ADDON ) );
	staticberg_source_test_assert( ! is_wp_error( $details ) && '2.1' === $details->version && 'Staticberg Test Addon' === $details->name && str_contains( $details->sections['changelog'], $repo_url . '/releases/tag/v2.1' ), 'The details do not name the plugin or link to the release: ' . wp_json_encode( $details ) );
	staticberg_source_test_assert( is_wp_error( plugins_api( 'plugin_information', array( 'slug' => STATICBERG_TEST_BLOCKS ) ) ), 'Another plugin must still be looked up on WordPress.org.' );

	// Nothing updates it without being asked, even on a site that updates everything else automatically.
	add_filter( 'auto_update_plugin', '__return_true' );
	$automatic = static fn( string $file ): bool => (bool) wp_is_auto_update_forced_for_item( 'plugin', null, (object) array( 'plugin' => $file ) );
	staticberg_source_test_assert( ! $automatic( $addon_file ) && $automatic( $blocks_file ), 'Only the GitHub plugin must be kept from updating automatically.' );
	remove_filter( 'auto_update_plugin', '__return_true' );
	$listed = get_site_option( 'auto_update_plugins', array() );
	update_site_option( 'auto_update_plugins', array( $addon_file, $blocks_file ) );
	staticberg_source_test_assert( array( $blocks_file ) === get_site_option( 'auto_update_plugins' ), 'The Plugins screen would announce an automatic update of the GitHub plugin.' );
	update_site_option( 'auto_update_plugins', $listed );

	$snapshot  = ( new SiteSnapshot() )->take()['plugins']['hash'];
	$installed = WP_PLUGIN_DIR . '/' . STATICBERG_TEST_ADDON;
	// What the Plugins screen's "Update now" link and the Updates screen run.
	$update = static function () use ( $addon_file ): mixed {
		$result = ( new Plugin_Upgrader( new WP_Ajax_Upgrader_Skin() ) )->bulk_upgrade( array( $addon_file ) );

		return $result[ $addon_file ] ?? null;
	};
	SourceFilesystem::write_file( $installed . '/.git/HEAD', 'ref: refs/heads/main' );
	$result = $update();
	staticberg_source_test_assert( is_wp_error( $result ) && 'staticberg_conflict' === $result->get_error_code() && file_exists( $installed . '/.git/HEAD' ), 'A Git checkout was not protected: ' . wp_json_encode( $result ) );
	SourceFilesystem::remove_tree( $installed . '/.git' );
	wp_update_plugins();
	// The link without JavaScript deactivates the plugin first, which a release that cannot run must not leave so.
	copy( $staticberg_tmp . '/v2.1.zip', $staticberg_tmp . '/good.zip' );
	copy( $staticberg_tmp . '/v3.0.zip', $staticberg_tmp . '/v2.1.zip' );
	$skin = new WP_Ajax_Upgrader_Skin();
	( new Plugin_Upgrader( $skin ) )->upgrade( $addon_file );
	copy( $staticberg_tmp . '/good.zip', $staticberg_tmp . '/v2.1.zip' );
	staticberg_source_test_assert( 'incompatible_php_required_version' === $skin->get_errors()->get_error_code() && ! file_exists( $installed . '/extra.php' ), 'A release that cannot run was not refused: ' . wp_json_encode( $skin->get_errors() ) );
	staticberg_source_test_assert( is_plugin_active( $addon_file ) && 'v2.0' === get_option( SitePlugins::OPTION )[ STATICBERG_TEST_ADDON ]['release'], 'A refused update deactivated the plugin or was recorded.' );
	wp_update_plugins();
	$result = $update();
	staticberg_source_test_assert( is_array( $result ) && file_exists( $installed . '/extra.php' ) && is_plugin_active( $addon_file ), 'The update was not installed: ' . wp_json_encode( $result ) );
	$record = get_option( SitePlugins::OPTION )[ STATICBERG_TEST_ADDON ];
	staticberg_source_test_assert( 'v2.1' === $record['release'] && hash_file( 'sha256', $staticberg_tmp . '/v2.1.zip' ) === $record['sha256'], 'The update was not recorded: ' . wp_json_encode( $record ) );
	staticberg_source_test_assert( ( new SiteSnapshot() )->take()['plugins']['hash'] !== $snapshot, 'The same version from another release must count as a change.' );
	wp_update_plugins();
	staticberg_source_test_assert( ! isset( get_site_transient( 'update_plugins' )->response[ $addon_file ] ), 'An update was still offered afterwards.' );

	// A release that cannot run here is rolled back.
	$result = staticberg_plugin_test_code( static fn() => $installer->install_repository( $repo_url, 'v3.0', '', STATICBERG_TEST_ADDON, true, true ) );
	staticberg_source_test_assert( str_starts_with( $result, 'plugin_install_failed|' ) && str_contains( SourceFilesystem::read_file( $installed . '/addon.php' ), 'Version: 2.0' ), 'A plugin that cannot run replaced the old one: ' . $result );
	staticberg_source_test_assert( array() === (array) glob( WP_PLUGIN_DIR . '/.staticberg-plugin-*' ), 'A rolled back update left files behind.' );
	$outcome = $installer->install_repository( $repo_url, 'v2.0', '', STATICBERG_TEST_ADDON, true, true );
	staticberg_source_test_assert( $outcome['replaced'] && ! file_exists( $installed . '/extra.php' ), 'Replacing from the command line failed.' );

	// Deleting a plugin in WordPress forgets where it came from.
	deactivate_plugins( $addon_file, true );
	delete_plugins( array( $addon_file ) );
	staticberg_source_test_assert( ! isset( get_option( SitePlugins::OPTION )[ STATICBERG_TEST_ADDON ] ), 'A deleted plugin kept its record.' );
	wp_set_current_user( 0 );
	staticberg_source_test_assert( 401 === rest_do_request( $request )->get_status(), 'The endpoint must refuse visitors.' );
	wp_set_current_user( $admin );
} catch ( Throwable $failure ) {
	$failures[] = $failure->getMessage();
} finally {
	wp_delete_file( $staticberg_mock );
	// A refused update has WordPress put its backup back at the end of the request, here of the later update.
	remove_all_actions( 'shutdown', 10 );
	staticberg_plugin_test_remove();
	SourceFilesystem::remove_tree( $staticberg_tmp );
	staticberg_source_test_wipe();
}

if ( array() !== $failures ) {
	WP_CLI::error( 'Plugin integration failed: ' . implode( ' | ', $failures ) );
}
WP_CLI::success( 'Plugin integration passed.' );
