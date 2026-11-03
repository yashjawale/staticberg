<?php
/**
 * Tests web app manifest icon reference resolution.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\Assets\WebManifestReferenceExtractor;

/**
 * Verifies relative manifest icon URLs are made portable.
 */
final class WebManifestReferenceExtractorTest extends TestCase {
	/**
	 * Resolves manifest icons, screenshots, and shortcut icons against the manifest URL.
	 */
	public function test_resolves_nested_and_root_relative_icon_references(): void {
		$json = '{"icons":[{"src":"icons/app.png"},{"src":"/favicon.png"}],"screenshots":[{"src":"../screenshots/home.png"}],"shortcuts":[{"icons":[{"src":"icons/search.png"}]}]}';

		$references = ( new WebManifestReferenceExtractor() )->extract( $json, 'https://author.test/assets/site.webmanifest' );

		$this->assertSame(
			array(
				'https://author.test/assets/icons/app.png',
				'https://author.test/favicon.png',
				'https://author.test/screenshots/home.png',
				'https://author.test/assets/icons/search.png',
			),
			$references
		);
	}

	/**
	 * Ignores malformed manifests and embedded data URLs.
	 */
	public function test_ignores_invalid_json_and_data_urls(): void {
		$extractor = new WebManifestReferenceExtractor();

		$this->assertSame( array(), $extractor->extract( '{invalid', 'https://author.test/site.webmanifest' ) );
		$this->assertSame(
			array(),
			$extractor->extract( '{"icons":[{"src":"data:image/png;base64,AAAA"}]}', 'https://author.test/site.webmanifest' )
		);
	}

	/**
	 * Resolves manifest-relative icons when the manifest is at the site root.
	 */
	public function test_resolves_root_manifest_icon_without_extra_path_segment(): void {
		$references = ( new WebManifestReferenceExtractor() )->extract(
			'{"icons":[{"src":"icon.png"}]}',
			'https://author.test/site.webmanifest'
		);

		$this->assertSame( array( 'https://author.test/icon.png' ), $references );
	}
}
