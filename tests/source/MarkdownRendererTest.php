<?php
/**
 * Markdown conversion and link resolution tests.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Staticberg\Source\MarkdownDocument;
use Staticberg\Source\MarkdownLinks;
use Staticberg\Source\MarkdownRenderer;
use Staticberg\Source\SourceException;

/**
 * Covers the HTML policy and where link and image targets lead.
 */
final class MarkdownRendererTest extends TestCase {
	/**
	 * Renders a body, writing every target as its resolved type and value.
	 *
	 * @param string $body Markdown body.
	 * @return string Block markup.
	 */
	private function render( string $body ): string {
		$links = new MarkdownLinks(
			array(
				'docs/index.md'     => true,
				'docs/a/install.md' => true,
				'docs/a/other.md'   => true,
			),
			array(
				'docs/a/shot.png'          => true,
				'public/images/a logo.png' => true,
			)
		);

		return ( new MarkdownRenderer() )->render(
			new MarkdownDocument( 'docs/a/other.md', 'docs/a/other', 'Other', null, $body ),
			'Other',
			static function ( string $target, bool $is_image ) use ( $links ): string {
				$resolved = $links->resolve( $target, $is_image, 'docs/a/other.md' );

				return $resolved['type'] . ':' . $resolved['value'] . $resolved['suffix'];
			}
		);
	}

	/**
	 * Links and images resolve from the document's folder, or from the root when they start with a slash.
	 *
	 * @param string $markdown Markdown holding one target.
	 * @param string $expected Attribute in the output.
	 */
	#[DataProvider( 'targets' )]
	public function test_resolves_targets( string $markdown, string $expected ): void {
		$this->assertStringContainsString( $expected, $this->render( $markdown ) );
	}

	/**
	 * Lists targets and what they resolve to.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function targets(): array {
		return array(
			'sibling'         => array( '[x](install.md#step-1)', 'href="document:docs/a/install.md#step-1"' ),
			'parent folder'   => array( '[x](../index.md)', 'href="document:docs/index.md"' ),
			'from the root'   => array( '[x](/docs/index.md)', 'href="document:docs/index.md"' ),
			'site path'       => array( '[x](/about/)', 'href="site:/about/"' ),
			'external'        => array( '[x](https://example.com/a.md)', 'href="unchanged:https://example.com/a.md"' ),
			'mail'            => array( '[x](mailto:a@example.com)', 'href="unchanged:mailto:a@example.com"' ),
			'anchor'          => array( '[x](#usage)', 'href="unchanged:#usage"' ),
			'relative image'  => array( '![x](shot.png)', 'src="image:docs/a/shot.png"' ),
			'encoded image'   => array( '![x](<../../public/images/a logo.png>)', 'src="image:public/images/a logo.png"' ),
			'link to image'   => array( '[x](shot.png)', 'href="image:docs/a/shot.png"' ),
			'external image'  => array( '![x](https://example.com/a.png)', 'src="unchanged:https://example.com/a.png"' ),
			'reference style' => array( "[x][one]\n\n[one]: install.md", 'href="document:docs/a/install.md"' ),
		);
	}

	/**
	 * Broken, unsafe, and unsupported content fails instead of being dropped.
	 *
	 * @param string $markdown Markdown body.
	 * @param string $code     Expected error code.
	 */
	#[DataProvider( 'failures' )]
	public function test_refuses_unsupported_content( string $markdown, string $code ): void {
		try {
			$this->render( $markdown );
			$this->fail( 'The document must be rejected.' );
		} catch ( SourceException $exception ) {
			$this->assertSame( $code, $exception->get_error_code() );
			$this->assertSame( 'docs/a/other.md', $exception->get_source_path() );
		}
	}

	/**
	 * Lists content that must be refused.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function failures(): array {
		return array(
			'missing document' => array( '[x](nope.md)', 'missing_reference' ),
			'missing image'    => array( '![x](nope.png)', 'missing_reference' ),
			'leaves the root'  => array( '[x](../../../secret.md)', 'missing_reference' ),
			'encoded escape'   => array( '![x](%2e%2e/%2e%2e/%2e%2e/a.png)', 'missing_reference' ),
			'script link'      => array( '[x](javascript:alert(1))', 'unsupported_feature' ),
			'data image'       => array( '![x](data:image/png;base64,AA==)', 'unsupported_feature' ),
			'other local file' => array( '[x](../../composer.json)', 'unsupported_feature' ),
			'html block'       => array( "<div>\nHi\n</div>", 'unsupported_feature' ),
			'inline html'      => array( 'a <br> b', 'unsupported_feature' ),
			'script'           => array( '<script>alert(1)</script>', 'unsupported_feature' ),
			'after a comment'  => array( '<!-- a --> <b>bold</b>', 'unsupported_feature' ),
		);
	}

	/**
	 * Comments vanish, headings get anchors, and a heading repeating the title is dropped.
	 */
	public function test_converts_to_one_html_block(): void {
		$output = $this->render( "# Other\n\n<!-- markdownlint-disable -->\n\n## Get started\n\n| a |\n| - |\n| b |\n" );

		$this->assertStringStartsWith( "<!-- wp:html -->\n<h2 id=\"get-started\">Get started</h2>\n<table>", $output );
		$this->assertStringEndsWith( "</table>\n<!-- /wp:html -->", $output );
		$this->assertStringNotContainsString( 'markdownlint', $output );
	}

	/**
	 * Shortcodes and URLs in code samples are written so WordPress's filters leave them alone.
	 */
	public function test_protects_code_samples_from_wordpress_filters(): void {
		$output = $this->render( "```\n[gallery]\nhttps://example.com/video\n<!-- /wp:html -->\n```" );

		$this->assertStringContainsString( '&#91;gallery&#93;', $output );
		$this->assertStringContainsString( 'https&#58;//example.com/video', $output );
		$this->assertStringContainsString( '&lt;!-- /wp:html --&gt;', $output );
	}
}
