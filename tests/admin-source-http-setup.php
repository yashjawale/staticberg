<?php
/**
 * Prepares reversible fixtures for the authenticated admin source HTTP check.
 *
 * @package Staticberg\Tests
 */

use Staticberg\PortableSource\PortableSourceArchive;
use Staticberg\PortableSource\PortableDependencyResolver;
use Staticberg\PortableSource\PortableSourceWriter;

$fixture_directory   = __DIR__ . '/.admin-source-http';
$mu_plugin_directory = WP_CONTENT_DIR . '/mu-plugins';
wp_mkdir_p( $fixture_directory );
wp_mkdir_p( $mu_plugin_directory );

$option_names = array(
	'blogname',
	'WPLANG',
	'timezone_string',
	'blogdescription',
	'permalink_structure',
	'show_on_front',
	'page_on_front',
	'page_for_posts',
	'posts_per_page',
	'staticberg_source_identity',
	'staticberg_source_settings_baseline',
	'staticberg_source_identity_assets_baseline',
);
$options      = array();
foreach ( $option_names as $name ) {
	$sentinel         = new stdClass();
	$value            = get_option( $name, $sentinel );
	$options[ $name ] = array(
		'exists' => $sentinel !== $value,
		'value'  => $value,
	);
}
delete_option( 'staticberg_source_identity' );
delete_option( 'staticberg_source_settings_baseline' );
delete_option( 'staticberg_source_identity_assets_baseline' );

$source_id        = wp_generate_uuid4();
$configuration    = array(
	'formatVersion' => 1,
	'site'          => array(
		'source_id' => $source_id,
		'title'     => (string) get_option( 'blogname', '' ),
		'language'  => str_replace( '_', '-', get_locale() ),
		'timezone'  => '' !== wp_timezone_string() ? wp_timezone_string() : 'UTC',
		'tagline'   => (string) get_option( 'blogdescription', '' ),
	),
	'theme'         => array( 'slug' => get_stylesheet() ),
);
$source           = array(
	'configuration' => $configuration,
	'dependencies'  => ( new PortableDependencyResolver() )->resolve( $configuration, 'wp-env-test' ),
	'posts'         => array(),
	'pages'         => array(),
);
$source_directory = $fixture_directory . '/source';
( new PortableSourceWriter() )->write( $source_directory, $source );
wp_mkdir_p( $source_directory . '/public' );
file_put_contents( $source_directory . '/public/admin-http-fixture.txt', 'Admin source HTTP fixture.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Ensure export has a public source directory to merge into.
$source_archive = $fixture_directory . '/source.zip';
( new PortableSourceArchive() )->create( $source_directory, $source_archive );

$test_token         = strtolower( str_replace( '-', '', wp_generate_uuid4() ) );
$mu_plugin_path     = $mu_plugin_directory . '/staticberg-admin-source-http-test-' . $test_token . '.php';
$private_root       = sys_get_temp_dir() . '/staticberg-admin-source-http-' . $test_token;
$mu_plugin_contents = <<<'PHP'
<?php
define( 'STATICBERG_PRIVATE_DIR', '__PRIVATE_ROOT__' );
add_action(
	'admin_post_staticberg_test_source_cleanup',
	static function (): void {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'staticberg_admin_source_test_cleanup' ) ) {
			wp_die( 'Unauthorized test cleanup.', '', array( 'response' => 403 ) );
		}
		$root = STATICBERG_PRIVATE_DIR;
		if ( is_dir( $root ) && ! is_link( $root ) ) {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ( $iterator as $entry ) {
				if ( $entry->isDir() && ! $entry->isLink() ) {
					rmdir( $entry->getPathname() );
				} else {
					wp_delete_file( $entry->getPathname() );
				}
			}
			rmdir( $root );
		}
		wp_die( 'Test storage cleaned.', '', array( 'response' => 200 ) );
	}
);
PHP;
$mu_plugin_contents = str_replace( '__PRIVATE_ROOT__', $private_root, $mu_plugin_contents );
file_put_contents( $mu_plugin_path, $mu_plugin_contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Install a temporary, capability-protected test cleanup endpoint.

wp_set_current_user( 1 );
$session_token               = WP_Session_Tokens::get_instance( 1 )->create( time() + HOUR_IN_SECONDS );
$logged_cookie               = wp_generate_auth_cookie( 1, time() + HOUR_IN_SECONDS, 'logged_in', $session_token );
$_COOKIE[ LOGGED_IN_COOKIE ] = $logged_cookie;
$auth                        = array(
	'hash'    => COOKIEHASH,
	'auth'    => wp_generate_auth_cookie( 1, time() + HOUR_IN_SECONDS, 'auth', $session_token ),
	'secure'  => wp_generate_auth_cookie( 1, time() + HOUR_IN_SECONDS, 'secure_auth', $session_token ),
	'logged'  => $logged_cookie,
	'nonce'   => wp_create_nonce( 'staticberg_source_action' ),
	'cleanup' => wp_create_nonce( 'staticberg_admin_source_test_cleanup' ),
);
$backup                      = array(
	'options'      => $options,
	'source_id'    => $source_id,
	'mu_plugin'    => $mu_plugin_path,
	'private_root' => $private_root,
);
file_put_contents( $fixture_directory . '/backup.json', (string) wp_json_encode( $backup ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Preserve WordPress state needed for teardown.
file_put_contents( $fixture_directory . '/auth.json', (string) wp_json_encode( $auth ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Pass temporary authentication data to the host-side HTTP runner.
