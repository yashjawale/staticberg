<?php
/**
 * Tests which theme files are carried and which themes are supported.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

require_once __DIR__ . '/class-sourcefilestestcase.php';

use Staticberg\Source\SourceException;
use Staticberg\Source\PackageFiles;

/**
 * Verifies development and private files are left out and unsupported themes are rejected.
 */
final class PackageFilesTest extends SourceFilesTestCase {
	/**
	 * Skips hidden entries and node_modules, including symlinks inside them.
	 */
	public function test_lists_only_theme_files(): void {
		$this->put( 'style.css', '/* Theme Name: T */' );
		$this->put( 'assets/a.js', 'a' );
		$this->put( '.env', 'SECRET=1' );
		$this->put( '.git/config', 'x' );
		$this->put( 'assets/.DS_Store', 'x' );
		$this->put( 'node_modules/.bin/real', 'x' );
		symlink( 'real', $this->directory . '/node_modules/.bin/link' );

		$this->assertSame( array( 'assets/a.js', 'style.css' ), array_keys( PackageFiles::list( $this->directory ) ) );
	}

	/**
	 * Reads headers the way WordPress does.
	 */
	public function test_reads_style_headers(): void {
		$css = "/*\r\n * Theme Name: My Theme\r\n * Version: 1.2 */\r\n";

		$this->assertSame( 'My Theme', PackageFiles::header( $css, 'Theme Name' ) );
		$this->assertSame( '1.2', PackageFiles::header( $css, 'Version' ) );
		$this->assertSame( '', PackageFiles::header( $css, 'Template' ) );
	}

	/**
	 * Rejects directories that are not themes, classic themes, and child themes.
	 */
	public function test_requires_a_standalone_block_theme(): void {
		$this->put( 'empty/readme.txt', 'x' );
		$this->put( 'classic/style.css', '/* Theme Name: Classic */' );
		$this->put( 'child/style.css', "/*\nTheme Name: Child\nTemplate: parent\n*/" );
		$this->put( 'child/templates/index.html', 'x' );

		foreach ( array(
			'empty'   => 'invalid_file',
			'classic' => 'unsupported_feature',
			'child'   => 'unsupported_feature',
		) as $theme => $code ) {
			try {
				PackageFiles::assert_block_theme( PackageFiles::list( $this->directory . '/' . $theme ), $theme );
				$this->fail( "Expected the {$theme} theme to be rejected." );
			} catch ( SourceException $exception ) {
				$this->assertSame( $code, $exception->get_error_code() );
			}
		}

		$this->put( 'block/style.css', '/* Theme Name: Block */' );
		$this->put( 'block/templates/index.html', 'x' );
		PackageFiles::assert_block_theme( PackageFiles::list( $this->directory . '/block' ), 'block' );
	}
}
