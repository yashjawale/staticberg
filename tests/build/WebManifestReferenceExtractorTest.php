<?php
/**
 * Tests web app manifest icon reference resolution.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\Build\WebManifestReferenceExtractor;

/**
 * Verifies manifest image references are listed as written.
 */
final class WebManifestReferenceExtractorTest extends TestCase {
	/**
	 * Lists icons, screenshots, and shortcut icons without resolving them, so the collector can resolve each against the manifest URL.
	 */
	public function test_lists_nested_and_root_relative_icon_references_as_written(): void {
		$json = '{"icons":[{"src":"icons/app.png"},{"src":"/favicon.png"},{"src":"icons/app.png"}],"screenshots":[{"src":"../screenshots/home.png"}],"shortcuts":[{"icons":[{"src":"icons/search.png"}]}]}';

		$this->assertSame(
			array( 'icons/app.png', '/favicon.png', '../screenshots/home.png', 'icons/search.png' ),
			( new WebManifestReferenceExtractor() )->extract( $json )
		);
	}

	/**
	 * Ignores malformed manifests and entries without a usable `src`.
	 */
	public function test_ignores_invalid_json_and_entries_without_a_source(): void {
		$extractor = new WebManifestReferenceExtractor();

		$this->assertSame( array(), $extractor->extract( '{invalid' ) );
		$this->assertSame( array(), $extractor->extract( '{"icons":[{"src":""},{"src":7},"icon.png",{}]}' ) );
	}
}
