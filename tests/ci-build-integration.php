<?php
/**
 * Runs `wp staticberg ci-build` end to end inside the disposable wp-env site.
 *
 * @package Staticberg\Tests
 */

use Staticberg\Source\SourceFilesystem;

require_once __DIR__ . '/integration-helpers.php';

/**
 * Runs `wp staticberg ci-build` in its own process, as CI would, and returns what it printed.
 *
 * @param string $source      Source directory.
 * @param string $output      Output directory.
 * @param bool   $confirmed   Whether to pass --yes.
 * @param bool   $annotations Whether to behave as if running in GitHub Actions.
 * @return object{stdout: string, stderr: string, return_code: int} Process result.
 */
function staticberg_ci_build_run( string $source, string $output, bool $confirmed = true, bool $annotations = false ): object {
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- Test-only: the launched process inherits the variable that switches on GitHub annotations.
	putenv( $annotations ? 'GITHUB_ACTIONS=true' : 'GITHUB_ACTIONS' );

	return WP_CLI::runcommand(
		'--user=admin staticberg ci-build --source=' . escapeshellarg( $source ) . ' --destination=https://example.org/project/ --output=' . escapeshellarg( $output ) . ( $confirmed ? ' --yes' : '' ),
		array(
			'launch'     => true,
			'return'     => 'all',
			'exit_error' => false,
		)
	);
}

/**
 * Copies the golden fixture to a private directory so a test can damage it.
 *
 * @param string $target Directory to create.
 */
function staticberg_ci_build_copy_fixture( string $target ): void {
	$fixture = dirname( __DIR__ ) . '/fixtures/source';
	foreach ( SourceFilesystem::list_files( $fixture ) as $relative => $absolute ) {
		SourceFilesystem::copy_file( $absolute, $target . '/' . $relative );
	}
}

$fixture  = dirname( __DIR__ ) . '/fixtures/source';
$scratch  = trailingslashit( get_temp_dir() ) . 'staticberg-ci-build-' . bin2hex( random_bytes( 4 ) );
$checks   = 0;
$failures = array();

try {
	// Without --yes the command must refuse before it changes anything, including the sample content.
	staticberg_source_test_wipe();
	$hello  = staticberg_source_test_insert(
		array(
			'post_title' => 'Hello world!',
			'post_name'  => 'hello-world',
		)
	);
	$result = staticberg_ci_build_run( $fixture, $scratch . '/unconfirmed', false );
	staticberg_source_test_assert( 0 !== $result->return_code, 'ci-build without --yes must exit nonzero.' );
	staticberg_source_test_assert( str_contains( $result->stderr, '--yes' ), 'ci-build without --yes must say how to confirm: ' . $result->stderr );
	staticberg_source_test_assert( ! file_exists( $scratch . '/unconfirmed' ), 'An unconfirmed ci-build must not create output.' );
	staticberg_source_test_assert( 'publish' === get_post_status( $hello ), 'An unconfirmed ci-build must leave the site untouched.' );

	// An output path that exists is refused before anything is installed or imported.
	SourceFilesystem::write_file( $scratch . '/taken/keep.txt', 'mine' );
	$result = staticberg_ci_build_run( $fixture, $scratch . '/taken' );
	staticberg_source_test_assert( 0 !== $result->return_code, 'ci-build must refuse an existing output path.' );
	staticberg_source_test_assert( 'mine' === SourceFilesystem::read_file( $scratch . '/taken/keep.txt' ), 'An existing output path must not be touched.' );
	staticberg_source_test_assert( 'publish' === get_post_status( $hello ), 'A refused ci-build must not have imported anything.' );

	// The happy path: a source builds and validates under a project prefix.
	staticberg_source_test_wipe();
	$result = staticberg_ci_build_run( $fixture, $scratch . '/site' );
	staticberg_source_test_assert( 0 === $result->return_code, 'ci-build of the fixture must succeed: ' . $result->stderr . $result->stdout );
	staticberg_source_test_assert( str_contains( $result->stdout, 'Build environment: staticberg ' ), 'The log must identify the build environment: ' . $result->stdout );
	staticberg_source_test_assert( str_contains( $result->stdout, 'Built and validated' ), 'The log must report the validated build: ' . $result->stdout );
	foreach ( array( 'index.html', '404.html', 'welcome/index.html', 'staticberg-manifest.json', 'feed.xml', 'wp-sitemap.xml' ) as $expected ) {
		staticberg_source_test_assert( is_file( $scratch . '/site/' . $expected ), 'The build must write ' . $expected . '.' );
	}
	// The fixture's category base is `topics`. Archives planned before import changed it would be written under `category/`.
	staticberg_source_test_assert( is_file( $scratch . '/site/topics/news/world/index.html' ), 'Archives must use the imported category base.' );
	staticberg_source_test_assert( ! is_dir( $scratch . '/site/category' ), 'No archive may use the pre-import category base.' );
	staticberg_source_test_assert( str_contains( SourceFilesystem::read_file( $scratch . '/site/index.html' ), 'https://example.org/project/' ), 'Links must use the destination URL.' );

	// A link to a page that does not exist fails the build, names the file, and keeps the output for inspection.
	staticberg_source_test_wipe();
	staticberg_ci_build_copy_fixture( $scratch . '/broken-source' );
	$about = $scratch . '/broken-source/content/pages/about.html';
	SourceFilesystem::write_file( $about, SourceFilesystem::read_file( $about ) . "\n<!-- wp:paragraph -->\n<p><a href=\"/nowhere/\">Nowhere</a></p>\n<!-- /wp:paragraph -->\n" );
	$result = staticberg_ci_build_run( $scratch . '/broken-source', $scratch . '/broken', true, true );
	staticberg_source_test_assert( 0 !== $result->return_code, 'A build with a broken link must exit nonzero.' );
	staticberg_source_test_assert( str_contains( $result->stdout, '::error file=about/index.html::' ) && str_contains( $result->stdout, '/nowhere/' ), 'The broken link must be annotated on its file: ' . $result->stdout );
	staticberg_source_test_assert( is_file( $scratch . '/broken/about/index.html' ), 'A failed validation keeps its output for inspection.' );

	// A source that cannot be imported fails before any output exists.
	staticberg_source_test_wipe();
	staticberg_ci_build_copy_fixture( $scratch . '/bad-source' );
	SourceFilesystem::remove_tree( $scratch . '/bad-source/public/media/2026/10/photo.png' );
	$result = staticberg_ci_build_run( $scratch . '/bad-source', $scratch . '/bad' );
	staticberg_source_test_assert( 0 !== $result->return_code, 'A source with missing media must exit nonzero.' );
	staticberg_source_test_assert( str_contains( $result->stderr . $result->stdout, 'photo.png' ), 'The failure must name the missing file: ' . $result->stderr . $result->stdout );
	staticberg_source_test_assert( ! file_exists( $scratch . '/bad' ), 'A failed import must not leave output.' );
	$checks = 5;
} catch ( Throwable $failure ) {
	$failures[] = $failure->getMessage();
} finally {
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- Test-only: undo the GitHub Actions switch.
	putenv( 'GITHUB_ACTIONS' );
	SourceFilesystem::remove_tree( $scratch );
	staticberg_source_test_wipe();
}

if ( array() !== $failures ) {
	WP_CLI::error( 'ci-build integration failed: ' . implode( ' | ', $failures ) );
}
WP_CLI::success( sprintf( 'ci-build integration passed (%d scenarios).', $checks ) );
