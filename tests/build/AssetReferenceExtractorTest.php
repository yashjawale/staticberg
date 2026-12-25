<?php
/**
 * Tests extraction of local asset references from rendered HTML.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\Build\AssetReferenceExtractor;
use Staticberg\Build\Markup;

/**
 * Verifies metadata, icon, manifest, and ordinary resource extraction.
 */
final class AssetReferenceExtractorTest extends TestCase {
	/**
	 * Extracts social images, icons, manifests, and preload resources.
	 */
	public function test_extracts_metadata_and_linked_asset_urls(): void {
		$html = '<meta property="og:image" content="/uploads/social.png"><meta name="twitter:image" content="/uploads/social.png"><link rel="icon" href="/favicon.png"><link rel="apple-touch-icon" href="/apple.png"><link rel="manifest" href="/site.webmanifest"><link rel="preload" as="image" href="/hero.webp"><img src="/content.png">';

		$this->assertSame(
			array( '/uploads/social.png', '/favicon.png', '/apple.png', '/site.webmanifest', '/hero.webp', '/content.png' ),
			( new AssetReferenceExtractor() )->extract( $html )
		);
	}

	/**
	 * Keeps external asset URLs available to the collector for normal host filtering.
	 */
	public function test_extracts_external_metadata_image_reference(): void {
		$html = '<meta property="og:image" content="https://cdn.example.test/social.png">';

		$this->assertSame(
			array( 'https://cdn.example.test/social.png' ),
			( new AssetReferenceExtractor() )->extract( $html )
		);
	}

	/**
	 * Extracts images embedded in CDATA feed content.
	 */
	public function test_extracts_image_references_from_xml_feed_content(): void {
		$xml = '<rss xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel><item><content:encoded><![CDATA[<p>Post body</p><img src="http://author.test/wp-content/uploads/post-image.jpg" />]]></content:encoded></item></channel></rss>';

		$this->assertSame(
			array( 'http://author.test/wp-content/uploads/post-image.jpg' ),
			( new AssetReferenceExtractor() )->extract_xml( $xml )
		);
	}

	/**
	 * Extracts URLs from inline stylesheet declarations and style attributes.
	 */
	public function test_extracts_inline_css_dependencies(): void {
		$html = '<style>.hero { background-image: url("../images/hero.png"); }</style><div style="background: url(/wp-content/uploads/pattern.svg)"></div>';

		$this->assertSame(
			array( '../images/hero.png', '/wp-content/uploads/pattern.svg' ),
			( new AssetReferenceExtractor() )->extract( $html )
		);
	}

	/**
	 * Stops an unquoted CSS URL at its closing parenthesis, as in custom CSS saved in global styles.
	 */
	public function test_unquoted_inline_css_url_excludes_its_closing_parenthesis(): void {
		$html = '<style>a { background: url(https://site.test/wp-content/uploads/a.png); }</style>';

		$this->assertSame(
			array( 'https://site.test/wp-content/uploads/a.png' ),
			( new AssetReferenceExtractor() )->extract( $html )
		);
	}

	/**
	 * Collects plain links to files WordPress serves from disk, but not links to pages or PHP files.
	 */
	public function test_extracts_plain_links_to_uploaded_files(): void {
		$html = '<a href="https://example.test/blog/wp-content/uploads/2026/12/brochure.pdf#page=2">PDF</a>'
			. '<a href="/wp-content/uploads/photo.jpg?ver=2">Photo</a>'
			. '<map><area href="wp-includes/images/plan.png" alt="Plan"></map>'
			. '<a href="/about/">About</a><a href="/2026/12/version-1.0/">Post</a>'
			. '<a href="/wp-content/plugins/example/download.php?id=1">Script</a><a href="/wp-content/uploads/">Folder</a>';

		$this->assertSame(
			array(
				'https://example.test/blog/wp-content/uploads/2026/12/brochure.pdf#page=2',
				'/wp-content/uploads/photo.jpg?ver=2',
				'wp-includes/images/plan.png',
			),
			( new AssetReferenceExtractor() )->extract( $html )
		);
	}

	/**
	 * Collects explicit downloadable links without treating ordinary navigation as an asset.
	 */
	public function test_extracts_downloadable_links(): void {
		$html = '<a href="/files/guide.pdf" download>Download PDF</a><a href="/about/">About</a>';

		$this->assertSame(
			array( '/files/guide.pdf' ),
			( new AssetReferenceExtractor() )->extract( $html )
		);
	}

	/**
	 * Finds files named by script settings in a subdirectory install, and leaves directory prefixes and other URLs alone.
	 */
	public function test_extracts_file_urls_from_script_settings(): void {
		$html = '<script type="application/json">{"concatemoji":"https:\/\/ex.test\/blog\/wp-includes\/js\/emoji.min.js?ver=1","base":"https:\/\/ex.test\/blog\/wp-content\/plugins\/","page":"https:\/\/ex.test\/blog\/about\/"}</script>'
			. '<script>var a="https://ex.test/wp-content/a.json", m="https://ex.test/wp-content/a.js.map";</script>';

		$this->assertSame(
			array( 'https://ex.test/blog/wp-includes/js/emoji.min.js?ver=1', 'https://ex.test/wp-content/a.json' ),
			( new AssetReferenceExtractor() )->extract_code_urls( Markup::load_html( $html ) )
		);
	}
}
