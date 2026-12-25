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
	 * Names the file and target in a finding message.
	 */
	public function test_describes_a_finding_with_its_file_and_target(): void {
		$message = BuildDiagnostics::describe_finding(
			array(
				'code'   => 'broken_link',
				'path'   => 'about/index.html',
				'target' => '/missing/',
			)
		);

		$this->assertStringContainsString( 'about/index.html', $message );
		$this->assertStringContainsString( '/missing/', $message );
	}

	/**
	 * Never hides a finding whose code has no dedicated message.
	 */
	public function test_describes_an_unknown_finding_by_code(): void {
		$message = BuildDiagnostics::describe_finding(
			array(
				'code'   => 'something_new',
				'path'   => 'a.html',
				'target' => '',
			)
		);

		$this->assertStringContainsString( 'a.html', $message );
		$this->assertStringContainsString( 'something_new', $message );
	}

	/**
	 * Keeps the stable code next to a warning's translated text.
	 */
	public function test_describes_a_warning_with_its_code(): void {
		$message = BuildDiagnostics::describe_warning(
			array(
				'code'  => 'unsupported_search_link',
				'route' => 'index.html',
			)
		);

		$this->assertStringContainsString( 'index.html', $message );
		$this->assertStringEndsWith( '[unsupported_search_link]', $message );
	}

	/**
	 * Names the link a warning is about.
	 */
	public function test_names_the_link_in_a_warning(): void {
		$message = BuildDiagnostics::describe_warning(
			array(
				'code'   => 'unsupported_rest_link',
				'route'  => 'index.html',
				'target' => '/wp-json/',
			)
		);

		$this->assertStringContainsString( 'index.html links to /wp-json/', $message );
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
