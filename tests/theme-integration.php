<?php
/**
 * Rebuilds a site from each of the three theme sources inside the disposable wp-env site.
 *
 * Run with `npm run test:theme`. Package downloads are served from fixture ZIPs built here, never from
 * WordPress.org or GitHub. The script deletes content like the source integration test, and installs and
 * removes a theme named `staticberg-test-theme`.
 *
 * @package Staticberg\Tests
 */

use Staticberg\Source\SourceException;
use Staticberg\Source\SourceExporter;
use Staticberg\Source\SourceFilesystem;
use Staticberg\Source\ThemeInstaller;
use Staticberg\Source\GitHubReleases;
use Staticberg\Source\ThemeUpdate;

require_once __DIR__ . '/integration-helpers.php';

const STATICBERG_TEST_THEME = 'staticberg-test-theme';
const STATICBERG_TEST_REPO  = 'https://github.com/example/themes';

/**
 * Provides the files of a tiny block theme with its own PHP, stylesheet, template, and image.
 *
 * @param string $version Version header.
 * @return array<string, string> Theme-relative path => contents.
 */
function staticberg_theme_test_files( string $version = '1.2.3' ): array {
	return array(
		'style.css'            => "/*\nTheme Name: Staticberg Test Theme\nVersion: {$version}\n*/\nbody { background-image: url(assets/mark.svg); }\n",
		'theme.json'           => '{"version":3,"settings":{"color":{"palette":[{"slug":"brand","color":"#123456","name":"Brand"}]}}}',
		'functions.php'        => "<?php\nadd_action( 'wp_enqueue_scripts', static function () { wp_enqueue_style( 'staticberg-test-theme', get_stylesheet_uri(), array(), wp_get_theme()->get( 'Version' ) ); } );\n",
		'templates/index.html' => '<!-- wp:paragraph {"textColor":"brand"} --><p class="has-brand-color has-text-color">Rendered by the test theme</p><!-- /wp:paragraph --><!-- wp:post-title /--><!-- wp:post-content /-->',
		'assets/mark.svg'      => '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>',
	);
}

/**
 * Writes theme files into a directory.
 *
 * @param string                $directory Target directory.
 * @param array<string, string> $files     Relative path => contents.
 */
function staticberg_theme_test_write( string $directory, array $files ): void {
	foreach ( $files as $relative => $contents ) {
		SourceFilesystem::write_file( $directory . '/' . $relative, $contents );
	}
}

/**
 * Builds a ZIP package whose entries all sit under one wrapper directory.
 *
 * @param string                $zip_path New ZIP.
 * @param string                $wrapper  Wrapper directory name, or empty for none.
 * @param array<string, string> $files    Path inside the wrapper => contents.
 */
function staticberg_theme_test_package( string $zip_path, string $wrapper, array $files ): void {
	$zip = new ZipArchive();
	staticberg_source_test_assert( true === $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'Could not create a fixture package.' );
	foreach ( $files as $relative => $contents ) {
		$zip->addFromString( ltrim( $wrapper . '/' . $relative, '/' ), $contents );
	}
	$zip->close();
}

/**
 * Returns to a clean site: default theme active and the test theme not installed.
 */
function staticberg_theme_test_remove_theme(): void {
	switch_theme( 'twentytwentyfive' );
	SourceFilesystem::remove_tree( get_theme_root() . '/' . STATICBERG_TEST_THEME );
	staticberg_theme_test_refresh();
}

/**
 * Makes WordPress notice files this process added to or removed from the test theme's directory.
 */
function staticberg_theme_test_refresh(): void {
	search_theme_directories( true );
	wp_get_theme( STATICBERG_TEST_THEME )->cache_delete();
}

/**
 * Runs a theme install and returns the failure code, or '' on success.
 *
 * @param string $source    Source directory or ZIP.
 * @param bool   $confirmed Whether installing is confirmed.
 * @return string Error code and message joined by `|`.
 */
function staticberg_theme_test_install_code( string $source, bool $confirmed = true ): string {
	try {
		( new ThemeInstaller() )->install( $source, $confirmed );
	} catch ( SourceException $exception ) {
		return $exception->get_error_code() . '|' . $exception->getMessage();
	}

	return '';
}

/**
 * Describes a release as GitHub's API does.
 *
 * @param string             $tag        Tag name.
 * @param array<string, int> $assets     Asset ID by file name.
 * @param bool               $prerelease Whether it is marked as a pre-release.
 * @return array<string, mixed> Release.
 */
function staticberg_theme_test_release( string $tag, array $assets, bool $prerelease = false ): array {
	return array(
		'tag_name'   => $tag,
		'draft'      => false,
		'prerelease' => $prerelease,
		'assets'     => array_map(
			static fn( string $name, int $id ): array => array(
				'name'  => $name,
				'id'    => $id,
				'state' => 'uploaded',
			),
			array_keys( $assets ),
			array_values( $assets )
		),
	);
}

/**
 * Reads the theme an exported source declares.
 *
 * @param string $source Source directory.
 * @return array<string, string> Declaration in its source form.
 */
function staticberg_theme_test_declared( string $source ): array {
	return Staticberg\Source\SiteSettingsDocument::parse_theme( SourceFilesystem::read_file( $source . '/.staticberg/site.json' ) )->to_array();
}

/**
 * Asserts that a refused install left neither the theme nor staging directories behind.
 *
 * @param string $context What was refused.
 */
function staticberg_theme_test_assert_nothing_installed( string $context ): void {
	$leftovers = array_merge( (array) glob( get_theme_root() . '/' . STATICBERG_TEST_THEME ), (array) glob( get_theme_root() . '/.staticberg-theme-*' ) );
	staticberg_source_test_assert( array() === $leftovers && 'twentytwentyfive' === get_stylesheet(), $context . ' left files behind or changed the active theme.' );
}

$staticberg_tmp = trailingslashit( get_temp_dir() ) . 'staticberg-theme-test-' . bin2hex( random_bytes( 6 ) );
SourceFilesystem::make_directory( $staticberg_tmp );

// Serves fixture packages and release descriptions for the download hosts; anything else there fails instead of reaching the network.
$staticberg_packages = array();
$staticberg_api      = array();
$staticberg_serve    = static function ( $response, array $args, string $url ) use ( &$staticberg_packages, &$staticberg_api ) {
	// WordPress's installer checks for updates afterwards, which must not reach the network.
	if ( str_starts_with( $url, 'https://api.wordpress.org/' ) ) {
		return new WP_Error( 'http_request_failed', 'No requests to WordPress.org in tests.' );
	}
	if ( str_starts_with( $url, 'https://api.github.com/' ) ) {
		return array(
			'headers'  => array(),
			'body'     => $staticberg_api[ $url ] ?? '',
			'response' => array(
				'code'    => isset( $staticberg_api[ $url ] ) ? 200 : 404,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}
	if ( ! preg_match( '#^https://(downloads\.wordpress\.org|github\.com)/#', $url ) ) { // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- A host name in a pattern, not prose.
		return $response;
	}
	if ( ! isset( $staticberg_packages[ $url ] ) ) {
		return new WP_Error( 'http_request_failed', 'No fixture package for ' . $url );
	}
	SourceFilesystem::remove_tree( $args['filename'] );
	SourceFilesystem::copy_file( $staticberg_packages[ $url ], $args['filename'] );

	return array(
		'headers'  => array(),
		'body'     => '',
		'response' => array(
			'code'    => 200,
			'message' => 'OK',
		),
		'cookies'  => array(),
		'filename' => $args['filename'],
	);
};
add_filter( 'pre_http_request', $staticberg_serve, 10, 3 );

try {
	staticberg_source_test_assert( current_user_can( 'install_themes' ), 'Run this test as an administrator (--user=admin).' );
	staticberg_source_test_assert( '/%postname%/' === get_option( 'permalink_structure' ), 'Run `npm run test:theme`, which enables /%postname%/ permalinks first.' );

	$org_url     = 'https://downloads.wordpress.org/theme/' . STATICBERG_TEST_THEME . '.1.2.3.zip';
	$release_url = static fn( string $tag, string $asset = 'theme.zip' ): string => STATICBERG_TEST_REPO . '/releases/download/' . $tag . '/' . $asset;
	staticberg_theme_test_package( $staticberg_tmp . '/org.zip', STATICBERG_TEST_THEME, staticberg_theme_test_files() );
	// A release ZIP can carry files that must never be installed.
	staticberg_theme_test_package(
		$staticberg_tmp . '/release.zip',
		STATICBERG_TEST_THEME,
		staticberg_theme_test_files() + array(
			'.env'           => 'SECRET=1',
			'.github/ci.yml' => 'x',
		)
	);
	$staticberg_packages = array(
		$org_url                 => $staticberg_tmp . '/org.zip',
		$release_url( 'v1.0.0' ) => $staticberg_tmp . '/release.zip',
	);
	$api                 = 'https://api.github.com/repos/example/themes/';
	$staticberg_api      = array(
		$api . 'releases/tags/v1.0.0' => wp_json_encode( staticberg_theme_test_release( 'v1.0.0', array( 'theme.zip' => 1 ) ) ),
	);

	$requests = array(
		'wordpress.org' => array( 'source' => 'wordpress.org' ), // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- The source format's literal identifier, not prose.
		'github'        => array(
			'source'     => 'github',
			'repository' => STATICBERG_TEST_REPO,
			'release'    => 'v1.0.0',
		),
		'local'         => array( 'source' => 'local' ),
	);

	staticberg_theme_test_write( $staticberg_tmp . '/expected', staticberg_theme_test_files() );

	foreach ( $requests as $kind => $request ) {
		// Site A: the theme is installed by hand, then content is exported and built.
		staticberg_theme_test_remove_theme();
		staticberg_source_test_wipe();
		$theme_directory = get_theme_root() . '/' . STATICBERG_TEST_THEME;
		staticberg_theme_test_write( $theme_directory, staticberg_theme_test_files() + array( '.env' => 'SECRET=1' ) );
		staticberg_theme_test_refresh();
		switch_theme( STATICBERG_TEST_THEME );
		staticberg_source_test_insert(
			array(
				'post_title'   => 'Themed post',
				'post_name'    => 'themed-post',
				'post_content' => '<!-- wp:paragraph --><p>Body</p><!-- /wp:paragraph -->',
			)
		);
		$build_a = staticberg_source_test_build( $staticberg_tmp . '/build-a-' . $kind );
		staticberg_source_test_assert( str_contains( $build_a['index.html'], 'Rendered by the test theme' ), "{$kind}: site A was not rendered by the test theme." );

		// The local round trip goes through a ZIP so both source forms are installed from.
		$export_a = $staticberg_tmp . '/' . $kind . ( 'local' === $kind ? '.zip' : '' );
		( new SourceExporter() )->export( $export_a, $request );
		$files = 'local' === $kind ? array() : staticberg_source_test_hashes( $export_a );
		if ( 'local' === $kind ) {
			Staticberg\Source\SourceArchive::extract( $export_a, $staticberg_tmp . '/local-unpacked' );
			$files = staticberg_source_test_hashes( $staticberg_tmp . '/local-unpacked' );
		}
		$theme_files = array_values( preg_grep( '#^themes/#', array_keys( $files ) ) );
		$expected    = 'local' === $kind ? array_map( static fn( string $path ): string => 'themes/' . STATICBERG_TEST_THEME . '/' . $path, array_keys( staticberg_theme_test_files() ) ) : array();
		sort( $expected, SORT_STRING );
		staticberg_source_test_assert( $theme_files === $expected, "{$kind}: unexpected theme files in source: " . implode( ', ', $theme_files ) );

		// Site B: clean, without the theme. Import refuses to run and installs nothing by itself.
		staticberg_theme_test_remove_theme();
		staticberg_source_test_wipe();
		$result = staticberg_source_test_import_code( $export_a );
		staticberg_source_test_assert( str_starts_with( $result, 'theme_mismatch|' ), "{$kind}: import without the theme was not refused: {$result}" );
		staticberg_theme_test_assert_nothing_installed( "{$kind}: import" );
		$result = staticberg_theme_test_install_code( $export_a, false );
		staticberg_source_test_assert( str_starts_with( $result, 'confirmation_required|' ), "{$kind}: install ran without confirmation: {$result}" );
		staticberg_theme_test_assert_nothing_installed( "{$kind}: an unconfirmed install" );

		$result = staticberg_theme_test_install_code( $export_a );
		staticberg_source_test_assert( '' === $result && STATICBERG_TEST_THEME === get_stylesheet(), "{$kind}: install failed: {$result}" );
		staticberg_source_test_assert( array_keys( Staticberg\Source\ThemeFiles::list( $theme_directory ) ) === array_keys( Staticberg\Source\ThemeFiles::list( $staticberg_tmp . '/expected' ) ), "{$kind}: the installed theme files are not the declared ones." );
		staticberg_source_test_assert( ! file_exists( $theme_directory . '/.env' ) && ! file_exists( $theme_directory . '/.github' ), "{$kind}: hidden files were installed." );
		$result = staticberg_source_test_import_code( $export_a );
		staticberg_source_test_assert( '' === $result, "{$kind}: import after installing failed: {$result}" );

		// The declaration saved at import is reused, and the rebuilt site matches.
		( new SourceExporter() )->export( $staticberg_tmp . '/again-' . $kind );
		staticberg_source_test_assert( staticberg_source_test_hashes( $staticberg_tmp . '/again-' . $kind ) === $files, "{$kind}: re-exporting changed the source." );
		staticberg_source_test_assert_same_build( $build_a, staticberg_source_test_build( $staticberg_tmp . '/build-b-' . $kind ) );

		// An installed theme that matches is only activated; running again changes nothing and needs no confirmation.
		switch_theme( 'twentytwentyfive' );
		$outcome = ( new ThemeInstaller() )->install( $export_a, true );
		staticberg_source_test_assert( false === $outcome['installed'] && true === $outcome['activated'], "{$kind}: a matching installed theme was not simply activated." );
		$outcome = ( new ThemeInstaller() )->install( $export_a );
		staticberg_source_test_assert( false === $outcome['installed'] && false === $outcome['activated'], "{$kind}: installing again was not a no-op." );

		// A different installed theme under the same slug is never replaced.
		$changed = staticberg_theme_test_files( '9.9.9' );
		staticberg_theme_test_write( $theme_directory, $changed );
		staticberg_theme_test_refresh();
		switch_theme( 'twentytwentyfive' );
		$result = staticberg_theme_test_install_code( $export_a );
		staticberg_source_test_assert( str_starts_with( $result, 'theme_conflict|' ), "{$kind}: a conflicting theme was not refused: {$result}" );
		staticberg_source_test_assert( SourceFilesystem::read_file( $theme_directory . '/style.css' ) === $changed['style.css'] && 'twentytwentyfive' === get_stylesheet(), "{$kind}: a refused install changed the theme." );

		// Export must not repeat a record that no longer describes the theme's files.
		switch_theme( STATICBERG_TEST_THEME );
		if ( 'wordpress.org' === $kind ) {
			( new SourceExporter() )->export( $staticberg_tmp . '/updated' );
			staticberg_source_test_assert( '9.9.9' === staticberg_theme_test_declared( $staticberg_tmp . '/updated' )['version'], 'The WordPress.org pin did not follow the theme update.' );
		}
		if ( 'github' === $kind ) {
			try {
				( new SourceExporter() )->export( $staticberg_tmp . '/stale' );
				staticberg_source_test_assert( false, 'Export declared a release whose files had changed.' );
			} catch ( SourceException $exception ) {
				staticberg_source_test_assert( 'theme_mismatch' === $exception->get_error_code(), 'Unexpected error code ' . $exception->get_error_code() );
			}
			staticberg_source_test_assert( ! file_exists( $staticberg_tmp . '/stale' ), 'A failed export left output behind.' );
		}
	}

	// Import accepts a repository theme only after install-theme has compared it with the release.
	staticberg_theme_test_remove_theme();
	staticberg_source_test_wipe();
	delete_option( 'staticberg_themes' );
	$github_source        = $staticberg_tmp . '/github';
	$theme_directory      = get_theme_root() . '/' . STATICBERG_TEST_THEME;
	$edited               = staticberg_theme_test_files();
	$edited['style.css'] .= "\n/* Edited by hand. */\n";
	staticberg_theme_test_write( $theme_directory, $edited );
	staticberg_theme_test_refresh();
	switch_theme( STATICBERG_TEST_THEME );
	// Naming a release at export is the user's claim, not a check.
	( new SourceExporter() )->export( $staticberg_tmp . '/claimed', $requests['github'] );
	$result = staticberg_source_test_import_code( $github_source );
	staticberg_source_test_assert( str_starts_with( $result, 'theme_mismatch|' ), 'Import accepted an unchecked repository theme: ' . $result );
	$result = staticberg_theme_test_install_code( $github_source, false );
	staticberg_source_test_assert( str_starts_with( $result, 'theme_conflict|' ), 'Install accepted files that are not the release: ' . $result );
	// Files put there by hand that do match the release are recorded without changing the site.
	staticberg_theme_test_write( $theme_directory, staticberg_theme_test_files() );
	$result = staticberg_theme_test_install_code( $github_source, false );
	staticberg_source_test_assert( '' === $result, 'Checking a matching theme failed: ' . $result );
	staticberg_theme_test_write( $theme_directory, $edited );
	$result = staticberg_source_test_import_code( $github_source );
	staticberg_source_test_assert( str_starts_with( $result, 'theme_mismatch|' ), 'Import accepted a repository theme edited after its check: ' . $result );
	staticberg_theme_test_write( $theme_directory, staticberg_theme_test_files() );
	$result = staticberg_source_test_import_code( $github_source );
	staticberg_source_test_assert( '' === $result, 'Import refused a checked repository theme: ' . $result );

	// A theme can be installed straight from a release, and the next export declares it.
	staticberg_theme_test_remove_theme();
	staticberg_source_test_wipe();
	delete_option( 'staticberg_themes' );
	delete_option( 'staticberg_replaced_themes' );
	$arguments = array( STATICBERG_TEST_REPO, 'v1.0.0', '', STATICBERG_TEST_THEME );
	try {
		( new ThemeInstaller() )->install_repository( ...$arguments );
		staticberg_source_test_assert( false, 'A repository install ran without confirmation.' );
	} catch ( SourceException $exception ) {
		staticberg_source_test_assert( 'confirmation_required' === $exception->get_error_code(), 'Unexpected error code ' . $exception->get_error_code() );
	}
	staticberg_theme_test_assert_nothing_installed( 'An unconfirmed repository install' );
	staticberg_source_test_assert( false === get_option( 'staticberg_themes' ), 'A refused install recorded a declaration.' );
	$outcome = ( new ThemeInstaller() )->install_repository( ...array_merge( $arguments, array( true ) ) );
	staticberg_source_test_assert( $outcome['installed'] && STATICBERG_TEST_THEME === get_stylesheet(), 'The repository theme was not installed and activated.' );
	( new SourceExporter() )->export( $staticberg_tmp . '/from-repository' );
	$declared = staticberg_theme_test_declared( $staticberg_tmp . '/from-repository' );
	staticberg_source_test_assert(
		array(
			'source'     => 'github',
			'slug'       => STATICBERG_TEST_THEME,
			'repository' => STATICBERG_TEST_REPO,
			'release'    => 'v1.0.0',
			'asset'      => 'theme.zip',
			'sha256'     => hash_file( 'sha256', $staticberg_tmp . '/release.zip' ),
		) === $declared,
		'Export did not declare the installed release: ' . wp_json_encode( $declared )
	);

	// Another theme activated outside Staticberg is exported as itself, and switching back restores the release.
	switch_theme( 'twentytwentyfive' );
	( new SourceExporter() )->export( $staticberg_tmp . '/switched-away' );
	$other = staticberg_theme_test_declared( $staticberg_tmp . '/switched-away' );
	staticberg_source_test_assert( 'wordpress.org' === $other['source'] && 'twentytwentyfive' === $other['slug'], 'The newly active theme was not declared.' ); // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- The source format's literal identifier, not prose.
	switch_theme( STATICBERG_TEST_THEME );
	( new SourceExporter() )->export( $staticberg_tmp . '/switched-back' );
	staticberg_source_test_assert( staticberg_theme_test_declared( $staticberg_tmp . '/switched-back' ) === $declared, 'Switching back lost the repository declaration.' );

	// Moving to another release needs --replace, and only an untouched install is replaced.
	$next      = array( STATICBERG_TEST_REPO, 'v1.1.0', '', STATICBERG_TEST_THEME );
	$old_files = staticberg_theme_test_files();
	$new_files = staticberg_theme_test_files( '1.3.0' );
	$package   = static function ( array $files ) use ( $staticberg_tmp ): void {
		staticberg_theme_test_package( $staticberg_tmp . '/next.zip', STATICBERG_TEST_THEME, $files );
	};
	$package( $new_files );
	$staticberg_packages[ $release_url( 'v1.1.0' ) ] = $staticberg_tmp . '/next.zip';
	$staticberg_api[ $api . 'releases/tags/v1.1.0' ] = wp_json_encode( staticberg_theme_test_release( 'v1.1.0', array( 'theme.zip' => 2 ) ) );
	$theme_directory                                 = get_theme_root() . '/' . STATICBERG_TEST_THEME;
	$attempt     = static function ( bool $confirmed, bool $replace ) use ( $next ): string {
		try {
			( new ThemeInstaller() )->install_repository( ...array_merge( $next, array( $confirmed, $replace ) ) );
		} catch ( SourceException $exception ) {
			return $exception->get_error_code();
		}

		return '';
	};
	$assert_kept = static function ( string $context ) use ( $theme_directory, $old_files ): void {
		staticberg_source_test_assert( SourceFilesystem::read_file( $theme_directory . '/style.css' ) === $old_files['style.css'] && STATICBERG_TEST_THEME === get_stylesheet(), $context . ' changed the installed theme.' );
		staticberg_source_test_assert( array() === (array) glob( get_theme_root() . '/.staticberg-theme-*' ), $context . ' left staging directories behind.' );
	};

	staticberg_source_test_assert( 'theme_conflict' === $attempt( true, false ), 'Another release was installed without --replace.' );
	staticberg_source_test_assert( 'confirmation_required' === $attempt( false, true ), 'A replace ran without confirmation.' );
	$assert_kept( 'A refused replace' );
	// Hidden files are not compared, so deleting them would be silent data loss.
	SourceFilesystem::write_file( $theme_directory . '/.git/HEAD', 'ref: refs/heads/work' );
	staticberg_source_test_assert( 'theme_conflict' === $attempt( true, true ) && file_exists( $theme_directory . '/.git/HEAD' ), 'A Git checkout was replaced.' );
	SourceFilesystem::remove_tree( $theme_directory . '/.git' );
	SourceFilesystem::write_file( $theme_directory . '/notes.txt', 'Unpushed work.' );
	staticberg_source_test_assert( 'theme_conflict' === $attempt( true, true ) && file_exists( $theme_directory . '/notes.txt' ), 'An edited theme was replaced.' );
	SourceFilesystem::remove_tree( $theme_directory . '/notes.txt' );

	$package( array( 'style.css' => "/*\nTheme Name: Staticberg Test Theme\nRequires PHP: 99.0\n*/" ) + $new_files );
	staticberg_source_test_assert( 'theme_install_failed' === $attempt( true, true ), 'An incompatible release was accepted.' );
	$assert_kept( 'A failed replace' );

	$package( $new_files );
	$outcome = ( new ThemeInstaller() )->install_repository( ...array_merge( $next, array( true, true ) ) );
	staticberg_source_test_assert( $outcome['replaced'] && ! $outcome['installed'], 'The theme was not replaced.' );
	staticberg_source_test_assert( SourceFilesystem::read_file( $theme_directory . '/style.css' ) === $new_files['style.css'] && STATICBERG_TEST_THEME === get_stylesheet(), 'The new release is not the active theme.' );
	staticberg_source_test_assert( array() === (array) glob( get_theme_root() . '/.staticberg-theme-*' ), 'Replacing left staging directories behind.' );
	( new SourceExporter() )->export( $staticberg_tmp . '/replaced' );
	$declared_release = staticberg_theme_test_declared( $staticberg_tmp . '/replaced' )['release'];
	staticberg_source_test_assert( 'v1.1.0' === $declared_release, 'Export did not declare the new release.' );
	$result = staticberg_theme_test_install_code( $staticberg_tmp . '/wordpress.org' );
	staticberg_source_test_assert( str_starts_with( $result, 'theme_conflict|' ), 'A WordPress.org source overwrote a repository theme: ' . $result );
	try {
		( new ThemeInstaller() )->install( $staticberg_tmp . '/wordpress.org', true, true );
		staticberg_source_test_assert( false, 'A WordPress.org theme was replaced.' );
	} catch ( SourceException $exception ) {
		staticberg_source_test_assert( 'unsupported_feature' === $exception->get_error_code(), 'Unexpected error code ' . $exception->get_error_code() );
	}

	// A file replaced on GitHub under the same name is not the one the source pins.
	staticberg_theme_test_remove_theme();
	staticberg_source_test_wipe();
	delete_option( 'staticberg_themes' );
	$staticberg_packages[ $release_url( 'v1.0.0' ) ] = $staticberg_tmp . '/next.zip';
	$result = staticberg_theme_test_install_code( $staticberg_tmp . '/from-repository' );
	staticberg_source_test_assert( str_starts_with( $result, 'theme_install_failed|' ) && str_contains( $result, 'SHA-256' ), 'A replaced release file was accepted: ' . $result );
	staticberg_theme_test_assert_nothing_installed( 'A replaced release file' );
	$staticberg_packages[ $release_url( 'v1.0.0' ) ] = $staticberg_tmp . '/release.zip';

	// Release ZIPs come without a folder or with one of any name, and the theme still lands in its own.
	foreach ( array(
		'v0.3' => '',
		'v0.4' => 'theme-build',
	) as $release_tag => $folder ) {
		staticberg_theme_test_remove_theme();
		delete_option( 'staticberg_themes' );
		staticberg_theme_test_package( $staticberg_tmp . '/' . $release_tag . '.zip', $folder, staticberg_theme_test_files() + array( '.env' => 'SECRET=1' ) );
		$staticberg_packages[ $release_url( $release_tag ) ]      = $staticberg_tmp . '/' . $release_tag . '.zip';
		$staticberg_api[ $api . 'releases/tags/' . $release_tag ] = wp_json_encode( staticberg_theme_test_release( $release_tag, array( 'theme.zip' => 6 ) ) );
		( new ThemeInstaller() )->install_repository( STATICBERG_TEST_REPO, $release_tag, '', STATICBERG_TEST_THEME, true );
		$installed = array_keys( Staticberg\Source\ThemeFiles::list( get_theme_root() . '/' . STATICBERG_TEST_THEME ) );
		staticberg_source_test_assert( STATICBERG_TEST_THEME === get_stylesheet() && array_keys( Staticberg\Source\ThemeFiles::list( $staticberg_tmp . '/expected' ) ) === $installed, "A release ZIP with folder '{$folder}' was not installed as the theme." );
		staticberg_source_test_assert( ! file_exists( get_theme_root() . '/' . STATICBERG_TEST_THEME . '/.env' ), 'A hidden file was installed.' );
	}
	staticberg_theme_test_remove_theme();
	delete_option( 'staticberg_themes' );

	// The release's files are looked up, and an unclear choice is not guessed.
	$releases = new GitHubReleases();
	$failure  = static function ( string $tag, string $asset = '' ) use ( $releases ): string {
		try {
			$releases->pin( STATICBERG_TEST_REPO, $tag, $asset, '', 'theme_install_failed' );
		} catch ( SourceException $exception ) {
			return $exception->get_error_code() . '|' . $exception->getMessage();
		}

		return '';
	};
	staticberg_source_test_assert( str_starts_with( $failure( 'v9.9.9' ), 'release_not_found|' ), 'A missing release was found.' );
	$staticberg_api[ $api . 'releases/tags/v0.1' ] = wp_json_encode( staticberg_theme_test_release( 'v0.1', array() ) );
	staticberg_source_test_assert( str_starts_with( $failure( 'v0.1' ), 'release_asset|' ), 'A release without a ZIP was accepted.' );
	$two = array(
		'child.zip' => 3,
		'other.zip' => 4,
	);
	$staticberg_api[ $api . 'releases/tags/v0.2' ] = wp_json_encode( staticberg_theme_test_release( 'v0.2', $two ) );
	$result                                        = $failure( 'v0.2' );
	staticberg_source_test_assert( str_starts_with( $result, 'release_asset|' ) && str_contains( $result, 'child.zip, other.zip' ), 'One of several files was guessed: ' . $result );
	$staticberg_packages[ $release_url( 'v0.2', 'other.zip' ) ] = $staticberg_tmp . '/release.zip';
	$pin = $releases->pin( STATICBERG_TEST_REPO, 'v0.2', 'other.zip', '', 'theme_install_failed' );
	staticberg_source_test_assert( 'other.zip' === $pin['asset'] && STATICBERG_TEST_THEME === $pin['slug'], 'The named file or the ZIP\'s folder was not used.' );

	// A higher version with a ZIP is offered; pre-releases and releases without one are not.
	delete_option( 'staticberg_replaced_themes' );
	delete_transient( 'staticberg_theme_update' );
	// The newer release keeps the theme's version number, as one that forgets to raise it does.
	$package( $old_files + array( 'extra.css' => 'body{}' ) );
	$staticberg_api[ $api . 'releases?per_page=100' ] = wp_json_encode(
		array(
			staticberg_theme_test_release( 'v2.0.0', array( 'theme.zip' => 5 ), true ),
			staticberg_theme_test_release( 'v1.5.0', array() ),
			staticberg_theme_test_release( 'v1.1.0', array( 'theme.zip' => 2 ) ),
			staticberg_theme_test_release( 'v1.0.0', array( 'theme.zip' => 1 ) ),
		)
	);
	$installed                                        = array_merge( $arguments, array( true ) );
	( new ThemeInstaller() )->install_repository( ...$installed );

	// WordPress offers updates by folder name. A theme installed from a release does not get them, so nothing
	// replaces the pinned code; an unrelated theme still does.
	$offer   = array(
		'new_version' => '9.0.0',
		'package'     => 'https://downloads.wordpress.org/theme/x.zip',
	);
	$offered = static function () use ( $offer ): array {
		set_site_transient(
			'update_themes',
			(object) array(
				'response'     => array(
					STATICBERG_TEST_THEME => $offer,
					'twentytwentyfour'    => $offer,
				),
				'last_checked' => time(),
			)
		);

		return array_keys( get_site_transient( 'update_themes' )->response );
	};
	staticberg_source_test_assert( array( 'twentytwentyfour' ) === $offered(), 'A GitHub theme was offered another update.' );
	SourceFilesystem::write_file( $theme_directory . '/notes.txt', 'Local work.' );
	staticberg_source_test_assert( in_array( STATICBERG_TEST_THEME, $offered(), true ), 'A changed theme lost its WordPress updates.' );
	SourceFilesystem::remove_tree( $theme_directory . '/notes.txt' );
	// A symlink cannot be compared, and must not break the admin pages that read the offers.
	symlink( $theme_directory . '/style.css', $theme_directory . '/linked.css' );
	staticberg_source_test_assert( in_array( STATICBERG_TEST_THEME, $offered(), true ), 'A theme with a symlink was treated as untouched.' );
	SourceFilesystem::remove_tree( $theme_directory . '/linked.css' );
	delete_site_transient( 'update_themes' );

	$update = ( new ThemeUpdate() )->find();
	staticberg_source_test_assert( null !== $update && 'v1.1.0' === $update['latest'] && 2 === $update['assetId'], 'The newer release was not offered: ' . wp_json_encode( $update ) );
	$request = static function ( string $method, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/staticberg/v1/theme-update' );
		$request->set_body_params( $params );

		return rest_do_request( $request );
	};
	$offered = $request( 'GET' )->get_data();
	staticberg_source_test_assert( 'v1.1.0' === ( $offered['update']['latest'] ?? '' ) && true === $offered['canUpdate'], 'The dashboard was not told about the update.' );
	$before   = ( new Staticberg\Build\SiteSnapshot() )->take()['theme']['hash'];
	$response = $request(
		'POST',
		array(
			'release' => 'v1.1.0',
			'assetId' => 99,
		)
	);
	staticberg_source_test_assert( 'staticberg_release_changed' === ( $response->get_data()['code'] ?? '' ), 'A file other than the one shown was accepted.' );
	staticberg_source_test_assert( ! file_exists( $theme_directory . '/extra.css' ), 'A refused update changed the theme.' );
	$response = $request(
		'POST',
		array(
			'release' => 'v1.1.0',
			'assetId' => 2,
		)
	);
	staticberg_source_test_assert( 200 === $response->get_status() && file_exists( $theme_directory . '/extra.css' ), 'The theme was not updated: ' . wp_json_encode( $response->get_data() ) );
	staticberg_source_test_assert( null === ( new ThemeUpdate() )->find(), 'An update was still offered afterwards.' );
	staticberg_source_test_assert( ( new Staticberg\Build\SiteSnapshot() )->take()['theme']['hash'] !== $before, 'The update does not make the last build out of date.' );
	( new SourceExporter() )->export( $staticberg_tmp . '/updated-release' );
	$declared = staticberg_theme_test_declared( $staticberg_tmp . '/updated-release' );
	staticberg_source_test_assert( 'v1.1.0' === $declared['release'], 'Export did not declare the new release.' );

	// Bad packages fail with a reason and leave nothing behind.
	staticberg_theme_test_remove_theme();
	$source    = $staticberg_tmp . '/wordpress.org';
	$bad_cases = array(
		'wrong version'    => array( staticberg_theme_test_files( '2.0.0' ), 'theme_install_failed' ),
		// With index.php WordPress accepts it, so the refusal is Staticberg's.
		'classic theme'    => array( array_diff_key( staticberg_theme_test_files(), array( 'templates/index.html' => '' ) ) + array( 'index.php' => '<?php' ), 'unsupported_feature' ),
		'incompatible PHP' => array( array( 'style.css' => "/*\nTheme Name: Staticberg Test Theme\nVersion: 1.2.3\nRequires PHP: 99.0\n*/" ) + staticberg_theme_test_files(), 'theme_install_failed' ),
	);
	foreach ( $bad_cases as $name => list( $files, $code ) ) {
		staticberg_theme_test_package( $staticberg_tmp . '/bad.zip', STATICBERG_TEST_THEME, $files );
		$staticberg_packages[ $org_url ] = $staticberg_tmp . '/bad.zip';
		$result                          = staticberg_theme_test_install_code( $source );
		staticberg_source_test_assert( str_starts_with( $result, $code . '|' ), "A {$name} package was not refused: {$result}" );
		staticberg_theme_test_assert_nothing_installed( "A {$name} package" );
	}
	unset( $staticberg_packages[ $org_url ] );
	$result = staticberg_theme_test_install_code( $source );
	staticberg_source_test_assert( str_starts_with( $result, 'theme_install_failed|' ), 'A failed download was not reported: ' . $result );
	staticberg_theme_test_assert_nothing_installed( 'A failed download' );

	// Only administrators may add theme code.
	$editor = wp_insert_user(
		array(
			'user_login' => 'staticberg-theme-editor',
			'user_pass'  => wp_generate_password(),
			'role'       => 'editor',
		)
	);
	$admin  = get_current_user_id();
	wp_set_current_user( $editor );
	$result = staticberg_theme_test_install_code( $source );
	wp_set_current_user( $admin );
	wp_delete_user( $editor );
	staticberg_source_test_assert( str_starts_with( $result, 'forbidden|' ), 'A non-administrator install was not refused: ' . $result );

	staticberg_source_test_wipe();
	WP_CLI::success( 'Theme install and rebuild integration checks passed.' );
} finally {
	remove_filter( 'pre_http_request', $staticberg_serve, 10 );
	staticberg_theme_test_remove_theme();
	delete_option( 'staticberg_themes' );
	delete_option( 'staticberg_replaced_themes' );
	delete_transient( 'staticberg_theme_update' );
	SourceFilesystem::remove_tree( $staticberg_tmp );
}
