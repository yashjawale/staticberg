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
		);
	}

	/**
	 * Comments vanish, headings get anchors, and a heading repeating the title is dropped.
	 */
	public function test_converts_to_blocks(): void {
		$output = $this->render( "# Other\n\n<!-- markdownlint-disable -->\n\n## Get started\n\n### Établir\n\nText.\n\n---\n" );

		$this->assertStringStartsWith( "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\" id=\"get-started\">Get started</h2>\n<!-- /wp:heading -->", $output );
		$this->assertStringContainsString( "<!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\" id=\"établir\">", $output );
		$this->assertStringContainsString( "<!-- wp:paragraph -->\n<p>Text.</p>\n<!-- /wp:paragraph -->", $output );
		$this->assertStringContainsString( "<!-- wp:separator -->\n<hr class=\"wp-block-separator has-alpha-channel-opacity\" />", $output );
		$this->assertStringNotContainsString( 'markdownlint', $output );
	}

	/**
	 * Code, tables, and quotes inside a list are blocks too, so the theme's styles for them load.
	 */
	public function test_nests_blocks(): void {
		$output = $this->render( "3. Run:\n   ```bash\n   ls\n   ```\n4. Done\n\n> Quote\n\n| a |\n| -: |\n| b |\n" );

		$this->assertStringContainsString( "<!-- wp:list {\"ordered\":true,\"start\":3} -->\n<ol class=\"wp-block-list\" start=\"3\">", $output );
		$this->assertStringContainsString( "<!-- wp:code {\"className\":\"language-bash\"} -->\n<pre class=\"wp-block-code language-bash\"><code>ls</code></pre>\n<!-- /wp:code -->", $output );
		// The paragraphs of a tight list stay text of their items.
		$this->assertStringNotContainsString( '<p>Done', $output );
		$this->assertStringContainsString( "<!-- wp:quote -->\n<blockquote class=\"wp-block-quote\">\n<!-- wp:paragraph -->", $output );
		$this->assertStringContainsString( '<figure class="wp-block-table"><table>', $output );
		$this->assertStringContainsString( '<th class="has-text-align-right" data-align="right">a</th>', $output );
	}

	/**
	 * Code that names no language is plain text, fenced or indented, so that it gets the copy button.
	 */
	public function test_names_code_without_a_language_plain_text(): void {
		$output = $this->render( "```\nfenced\n```\n\n    indented\n" );

		foreach ( array( 'fenced', 'indented' ) as $code ) {
			$this->assertStringContainsString( "<!-- wp:code {\"className\":\"language-text\"} -->\n<pre class=\"wp-block-code language-text\"><code>{$code}</code></pre>\n<!-- /wp:code -->", $output );
		}
	}

	/**
	 * An image on its own is an image block; one inside a sentence stays there.
	 */
	public function test_converts_images(): void {
		$output = $this->render( "![x](shot.png)\n\n[![x](shot.png)](install.md)\n\nClick ![x](shot.png) here.\n" );

		$this->assertSame( 2, substr_count( $output, "<!-- wp:image -->\n<figure class=\"wp-block-image\">" ) );
		$this->assertStringContainsString( '<p>Click <img style="max-width:100%" src="image:docs/a/shot.png" alt="x" /> here.</p>', $output );
	}

	/**
	 * Raw HTML is kept, except the tags GitHub shows as text; escaped text stays text.
	 */
	public function test_keeps_raw_html(): void {
		$output = $this->render( "Press <kbd>Ctrl</kbd>, not \\<div>.\n\n<details>\n<summary>More</summary>\n<!-- /wp:html -->\n\nHidden.\n\n</details>\n\n<script>alert(1)</script>\n" );

		$this->assertStringContainsString( '<kbd>Ctrl</kbd>, not &lt;div&gt;.', $output );
		$this->assertStringContainsString( "<!-- wp:html -->\n<details>\n<summary>More</summary>", $output );
		$this->assertStringContainsString( "<!-- wp:html -->\n</details>\n<!-- /wp:html -->", $output );
		$this->assertStringContainsString( '&lt;script>alert(1)&lt;/script>', $output );
		// The comment shaped like a block comment is gone, so only the three HTML blocks' own closers remain.
		$this->assertSame( 3, substr_count( $output, '<!-- /wp:html -->' ) );
	}

	/**
	 * A task is marked so its bullet can be hidden, in tight and loose lists; other items are not.
	 */
	public function test_marks_task_list_items(): void {
		foreach ( array( "- [x] Done\n- Plain\n", "- [ ] Open\n\n- Plain\n" ) as $markdown ) {
			$output = $this->render( $markdown );

			$this->assertSame( 1, substr_count( $output, '<li class="task-list-item">' ) );
			$this->assertSame( 1, substr_count( $output, '<li>' ) );
		}
	}

	/**
	 * A marker alone on the first line of a top-level quote makes a titled group of its kind.
	 *
	 * @param string $markdown Markdown holding one alert.
	 * @param string $type     Kind of alert.
	 * @param string $title    Title shown.
	 */
	#[DataProvider( 'alerts' )]
	public function test_converts_alerts( string $markdown, string $type, string $title ): void {
		$output = $this->render( $markdown );

		$this->assertStringContainsString( "<!-- wp:group {\"className\":\"markdown-alert markdown-alert-{$type}\"} -->\n<div class=\"wp-block-group markdown-alert markdown-alert-{$type}\">\n<!-- wp:paragraph {\"className\":\"markdown-alert-title\"} -->\n<p class=\"markdown-alert-title\"><strong>{$title}</strong></p>", $output );
		$this->assertStringNotContainsString( '<blockquote', $output );
		$this->assertStringContainsString( 'Body', $output );
		$this->assertStringNotContainsString( '&#91;!', $output );
	}

	/**
	 * Lists alerts as GitHub writes them.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public static function alerts(): array {
		return array(
			'note'                => array( "> [!NOTE]\n> Body", 'note', 'Note' ),
			'tip'                 => array( "> [!TIP]\n> Body", 'tip', 'Tip' ),
			'important'           => array( "> [!IMPORTANT]\n>\n> Body", 'important', 'Important' ),
			'warning, any case'   => array( "> [!Warning]  \n> Body", 'warning', 'Warning' ),
			'caution, lazy line'  => array( "> [!CAUTION]\nBody", 'caution', 'Caution' ),
			'after other content' => array( "Text.\n\n> [!NOTE]\n> Body", 'note', 'Note' ),
		);
	}

	/**
	 * Anything else stays an ordinary quote showing the marker.
	 *
	 * @param string $markdown Markdown that is not an alert.
	 */
	#[DataProvider( 'quotes' )]
	public function test_leaves_other_quotes( string $markdown ): void {
		$output = $this->render( $markdown );

		$this->assertStringNotContainsString( 'markdown-alert', $output );
		$this->assertStringContainsString( '&#91;!', $output );
	}

	/**
	 * Lists text that only looks like an alert.
	 *
	 * @return array<string, array{string}>
	 */
	public static function quotes(): array {
		return array(
			'text on the same line'  => array( '> [!NOTE] Body' ),
			'no content'             => array( '> [!NOTE]' ),
			'marker on a later line' => array( "> Body\n> [!NOTE]\n> Body" ),
			'escaped'                => array( "> \\[!NOTE]\n> Body" ),
			'inside a list'          => array( "- > [!NOTE]\n  > Body" ),
			'unknown kind'           => array( "> [!DANGER]\n> Body" ),
		);
	}

	/**
	 * Shortcodes and URLs that WordPress would replace are written so its filters leave them alone.
	 */
	public function test_protects_text_from_wordpress_filters(): void {
		$output = $this->render( "```\n[gallery]\nhttps://example.com/video\n<!-- /wp:html -->\n```\n\n<div>\nhttps://example.com/alone\n<p>https://example.com/paragraph</p>\n</div>" );

		$this->assertStringContainsString( '&#91;gallery&#93;', $output );
		$this->assertStringContainsString( 'https&#58;//example.com/video', $output );
		$this->assertStringContainsString( '&lt;!-- /wp:html --&gt;', $output );
		$this->assertStringContainsString( 'https&#58;//example.com/alone', $output );
		$this->assertStringContainsString( '<p>https&#58;//example.com/paragraph</p>', $output );
	}
}
