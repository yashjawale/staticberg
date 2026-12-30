<?php
/**
 * Tests the wording and CI log format of build diagnostics.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\Build\BuildDiagnostics;

/**
 * Verifies messages name their file and code, and that annotations cannot be forged.
 */
final class BuildDiagnosticsTest extends TestCase {
	/**
	 * Names the file, the address, and the stable code.
	 */
	public function test_describes_a_line_with_its_file_target_and_code(): void {
		$this->assertSame(
			'about/index.html links to a missing page. /missing/ is not part of the static site. Publish that page, or change the link. [broken_link]',
			BuildDiagnostics::describe_line( 'broken_link', 'about/index.html', '/missing/' )
		);
	}

	/**
	 * Adds the file when the wording speaks of the whole site.
	 */
	public function test_adds_what_the_wording_leaves_out(): void {
		$this->assertStringEndsWith( '[admin_link_removed, index.html]', BuildDiagnostics::describe_line( 'admin_link_removed', 'index.html' ) );
	}

	/**
	 * Does not report a skipped optional file as a broken link.
	 */
	public function test_describes_a_skipped_optional_route(): void {
		$this->assertStringStartsWith( 'wp-sitemap.xml was skipped.', BuildDiagnostics::describe_line( 'optional_route_not_found', 'wp-sitemap.xml' ) );
	}

	/**
	 * Never hides a code that has no dedicated wording.
	 */
	public function test_describes_an_unknown_code(): void {
		$message = BuildDiagnostics::describe_line( 'something_new', 'a.html' );

		$this->assertStringContainsString( 'a.html', $message );
		$this->assertStringEndsWith( '[something_new]', $message );
	}

	/**
	 * Formats a workflow command with a file property.
	 */
	public function test_formats_an_annotation(): void {
		$this->assertSame( '::error file=a.html::Broken', BuildDiagnostics::annotation( 'error', 'Broken', 'a.html' ) );
		$this->assertSame( '::warning::Careful', BuildDiagnostics::annotation( 'warning', 'Careful' ) );
	}

	/**
	 * Encodes line breaks and property separators, so page content cannot end the command or start another.
	 */
	public function test_escapes_annotation_values(): void {
		$this->assertSame( '::error file=a%3Ab%2Cc.html::100%25%0A::notice::forged', BuildDiagnostics::annotation( 'error', "100%\n::notice::forged", 'a:b,c.html' ) );
	}
}
