<?php
/**
 * Tests static destination URL rewriting.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Staticberg\Build\UrlRewriter;

/**
 * Verifies local URL rewriting at root and project paths.
 */
final class UrlRewriterTest extends TestCase {
	/**
	 * Confirms same-site URLs are rewritten for a project prefix and external links remain intact.
	 */
	public function test_rewrites_local_and_preserves_external_urls(): void {
		$html = '<html><body><a href="http://author.test/about/">About</a><img src="/wp-content/image.svg" srcset="/small.png 1x, https://cdn.test/large.png 2x"><script>const asset = "http://author.test/wp-includes/js/example.js";</script><a href="https://external.test/">External</a></body></html>';

		$rewritten = UrlRewriter::get_instance()->rewrite_html( $html, 'http://author.test/', 'https://pages.test/my-project/' );

		$this->assertStringContainsString( 'https://pages.test/my-project/about/', $rewritten );
		$this->assertStringContainsString( 'https://pages.test/my-project/wp-content/image.svg', $rewritten );
		$this->assertStringContainsString( 'https://pages.test/my-project/small.png 1x', $rewritten );
		$this->assertStringContainsString( 'https://pages.test/my-project/wp-includes/js/example.js', $rewritten );
		$this->assertStringContainsString( 'https://cdn.test/large.png 2x', $rewritten );
		$this->assertStringContainsString( 'https://external.test/', $rewritten );
	}

	/**
	 * Converts query-style pagination links into static-host-compatible paths.
	 */
	public function test_rewrites_query_style_pagination_to_path_routes(): void {
		$html = '<a href="http://author.test/?paged=2">Next</a><a href="http://author.test/category/news/?paged=3">More</a>';

		$rewritten = UrlRewriter::get_instance()->rewrite_html( $html, 'http://author.test/', 'https://pages.test/project/' );

		$this->assertStringContainsString( 'https://pages.test/project/page/2/', $rewritten );
		$this->assertStringContainsString( 'https://pages.test/project/category/news/page/3/', $rewritten );
		$this->assertStringNotContainsString( '?paged=', $rewritten );
	}

	/**
	 * Rewrites collected resources in inline CSS, object data, and responsive image source attributes.
	 */
	public function test_rewrites_all_collected_html_asset_references(): void {
		$html = '<div style="background-image:url(http://author.test/wp-content/uploads/attr.svg)"></div><style>.probe{background-image:url(/wp-content/uploads/block.svg)}</style><object data="http://author.test/wp-content/uploads/object.svg"></object><link rel="preload" imagesrcset="/wp-content/uploads/small.svg 1x, http://author.test/wp-content/uploads/large.svg 2x">';

		$rewritten = UrlRewriter::get_instance()->rewrite_html( $html, 'http://author.test/', 'https://static.test/project/' );

		$this->assertStringContainsString( 'https://static.test/project/wp-content/uploads/attr.svg', $rewritten );
		$this->assertStringContainsString( 'https://static.test/project/wp-content/uploads/block.svg', $rewritten );
		$this->assertStringContainsString( 'data="https://static.test/project/wp-content/uploads/object.svg"', $rewritten );
		$this->assertStringContainsString( 'https://static.test/project/wp-content/uploads/small.svg 1x', $rewritten );
		$this->assertStringContainsString( 'https://static.test/project/wp-content/uploads/large.svg 2x', $rewritten );
		$this->assertStringNotContainsString( 'http://author.test', $rewritten );
	}

	/**
	 * Rewrites local social preview images while preserving external metadata images.
	 */
	public function test_rewrites_social_metadata_image_urls(): void {
		$html = '<meta property="og:image" content="http://author.test/uploads/social.png"><meta name="twitter:image" content="https://cdn.test/social.png">';

		$rewritten = UrlRewriter::get_instance()->rewrite_html( $html, 'http://author.test/', 'https://pages.test/project/' );

		$this->assertStringContainsString( 'content="https://pages.test/project/uploads/social.png"', $rewritten );
		$this->assertStringContainsString( 'content="https://cdn.test/social.png"', $rewritten );
	}

	/**
	 * Rewrites sitemap and feed URLs in XML while preserving external and opaque identifiers.
	 */
	public function test_rewrites_xml_urls(): void {
		$xml = '<?xml-stylesheet type="text/xsl" href="http://author.test/wp-sitemap.xsl"?><urlset xmlns:atom="http://www.w3.org/2005/Atom" xmlns:wfw="http://wellformedweb.org/CommentAPI/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"><url><loc>http://author.test/about/</loc><image:image><image:loc>https://cdn.test/image.png</image:loc></image:image></url><item><guid isPermaLink="false">post-123</guid><link>http://author.test/post/</link><atom:link href="http://author.test/feed/" rel="self" type="application/rss+xml"/><atom:link href="http://author.test/post/" rel="alternate" type="text/html"/><comments>http://author.test/post/#comments</comments><wfw:commentRss>http://author.test/post/feed/</wfw:commentRss><description></description><content:encoded><![CDATA[<p>Body</p><img src="http://author.test/wp-content/uploads/image.png" />]]></content:encoded></item></urlset>';

		$rewritten = UrlRewriter::get_instance()->rewrite_xml( $xml, 'http://author.test/', 'https://pages.test/project/' );

		$this->assertStringContainsString( '<loc>https://pages.test/project/about/</loc>', $rewritten );
		$this->assertStringContainsString( '<image:loc>https://cdn.test/image.png</image:loc>', $rewritten );
		$this->assertStringContainsString( '<guid isPermaLink="false">post-123</guid>', $rewritten );
		$this->assertStringContainsString( '<link>https://pages.test/project/post/</link>', $rewritten );
		$this->assertStringNotContainsString( 'xml-stylesheet', $rewritten );
		$this->assertStringNotContainsString( 'author.test', $rewritten );
		$this->assertStringContainsString( 'href="https://pages.test/project/feed.xml"', $rewritten );
		$this->assertStringContainsString( 'href="https://pages.test/project/post/" rel="alternate" type="text/html"', $rewritten );
		$this->assertStringNotContainsString( '<comments>', $rewritten );
		$this->assertStringNotContainsString( 'commentRss', $rewritten );
		$this->assertStringContainsString( 'https://pages.test/project/wp-content/uploads/image.png', $rewritten );
	}

	/**
	 * Maps native WordPress feed discovery links to static XML aliases.
	 */
	public function test_rewrites_pretty_and_query_feed_discovery_links(): void {
		$html = '<link rel="alternate" type="application/rss+xml" href="http://author.test/feed/"><link rel="alternate" type="application/atom+xml" href="http://author.test/feed/atom/"><link rel="alternate" type="application/rss+xml" href="http://author.test/?feed=rss"><link rel="alternate" type="application/rdf+xml" href="http://author.test/feed/rdf/"><link rel="alternate" type="application/rss+xml" href="http://author.test/feed/rss2/">';

		$rewritten = UrlRewriter::get_instance()->rewrite_html( $html, 'http://author.test/', 'https://pages.test/project/' );

		$this->assertStringContainsString( 'href="https://pages.test/project/feed.xml"', $rewritten );
		$this->assertStringContainsString( 'href="https://pages.test/project/feed-atom.xml"', $rewritten );
		$this->assertStringContainsString( 'href="https://pages.test/project/feed-rss.xml"', $rewritten );
		$this->assertStringContainsString( 'href="https://pages.test/project/feed-rdf.xml"', $rewritten );
		$this->assertStringContainsString( 'href="https://pages.test/project/feed-rss2.xml"', $rewritten );
	}

	/**
	 * Pins how a feed discovery URL's path and `feed` query argument choose a static alias.
	 *
	 * @param string      $site_url WordPress site URL.
	 * @param string      $href     Feed discovery URL.
	 * @param string|null $expected Expected alias filename, or null when the link is removed.
	 */
	#[DataProvider( 'feed_discovery_provider' )]
	public function test_maps_feed_discovery_variants( string $site_url, string $href, ?string $expected ): void {
		$html = '<link rel="alternate" type="application/rss+xml" href="' . $href . '">';

		$rewritten = UrlRewriter::get_instance()->rewrite_html( $html, $site_url, 'https://pages.test/project/' );

		if ( null === $expected ) {
			$this->assertStringNotContainsString( '<link', $rewritten );
			return;
		}
		$this->assertStringContainsString( 'href="https://pages.test/project/' . $expected . '"', $rewritten );
	}

	/**
	 * Provides feed discovery URLs and the alias each one maps to.
	 *
	 * @return array<string, array{string, string, string|null}> Test cases.
	 */
	public static function feed_discovery_provider(): array {
		return array(
			'query rss2 on home'        => array( 'http://author.test/', 'http://author.test/?feed=rss2', 'feed.xml' ),
			'query atom on home'        => array( 'http://author.test/', 'http://author.test/?feed=atom', 'feed-atom.xml' ),
			'query rss2 on feed path'   => array( 'http://author.test/', 'http://author.test/feed/?feed=rss2', 'feed.xml' ),
			'query rss2 on atom path'   => array( 'http://author.test/', 'http://author.test/feed/atom/?feed=rss2', 'feed-rss2.xml' ),
			'query atom on rss2 path'   => array( 'http://author.test/', 'http://author.test/feed/rss2/?feed=atom', 'feed-atom.xml' ),
			'pretty path without slash' => array( 'http://author.test/', 'http://author.test/feed/rdf', 'feed-rdf.xml' ),
			'subdirectory install'      => array( 'http://author.test/wp/', 'http://author.test/wp/feed/atom/', 'feed-atom.xml' ),
			'unknown query format'      => array( 'http://author.test/', 'http://author.test/?feed=comments-rss2', null ),
			'unknown path format'       => array( 'http://author.test/', 'http://author.test/feed/json/', null ),
			'nested feed path'          => array( 'http://author.test/', 'http://author.test/feed/atom/extra/', null ),
		);
	}

	/**
	 * Removes feed discovery URLs for comments and per-post feeds that are not exported.
	 */
	public function test_removes_unsupported_feed_discovery_links(): void {
		$html = '<link rel="alternate" type="application/rss+xml" href="http://author.test/post/comments/feed/"><link rel="alternate" type="application/rss+xml" href="http://author.test/blog/hello-world/feed/">';

		$rewritten = UrlRewriter::get_instance()->rewrite_html( $html, 'http://author.test/', 'https://static.test/project/' );

		$this->assertStringNotContainsString( 'comments/feed', $rewritten );
		$this->assertStringNotContainsString( 'hello-world/feed', $rewritten );
	}

	/**
	 * Rewrites sitemap locations in plain-text robots directives.
	 */
	public function test_rewrites_robots_sitemap_directive(): void {
		$text = "User-agent: *\nAllow: /\nDisallow: /wp-admin/\nSitemap: http://author.test/wp-sitemap.xml\n";

		$rewritten = UrlRewriter::get_instance()->rewrite_text( $text, 'http://author.test/', 'https://pages.test/project/' );

		$this->assertStringContainsString( 'Sitemap: https://pages.test/project/wp-sitemap.xml', $rewritten );
		$this->assertStringContainsString( 'Allow: /project/', $rewritten );
		$this->assertStringContainsString( 'Disallow: /project/wp-admin/', $rewritten );
		$this->assertStringNotContainsString( 'author.test', $rewritten );
	}

	/**
	 * Rewrites source-site URLs in CSS while preserving relative and external resources.
	 */
	public function test_rewrites_absolute_css_assets(): void {
		$css = '.site { background: url("http://author.test/wp-content/uploads/bg.png"); } @import "/wp-content/themes/example/theme.css"; .remote { background: url(https://cdn.test/remote.png); } .relative { src: url(../fonts/site.woff2); } .suffix { background: url(/a.png), url(/a.png.bak); } /* sourceURL=http://author.test/wp-includes/style.css */';

		$rewritten = UrlRewriter::get_instance()->rewrite_css( $css, 'http://author.test/', 'https://pages.test/project/' );

		$this->assertStringContainsString( 'https://pages.test/project/wp-content/uploads/bg.png', $rewritten );
		$this->assertStringContainsString( 'https://pages.test/project/wp-content/themes/example/theme.css', $rewritten );
		$this->assertStringContainsString( 'https://cdn.test/remote.png', $rewritten );
		$this->assertStringContainsString( '../fonts/site.woff2', $rewritten );
		$this->assertStringContainsString( 'url(https://pages.test/project/a.png.bak)', $rewritten );
		$this->assertStringNotContainsString( 'http://author.test', $rewritten );
	}

	/**
	 * Confirms a root-domain destination does not retain the authoring origin.
	 */
	public function test_rewrites_local_urls_for_root_destination(): void {
		$rewritten = UrlRewriter::get_instance()->rewrite_html( '<img src="http://author.test/uploads/image.png">', 'http://author.test/', 'https://static.test/' );

		$this->assertStringContainsString( 'https://static.test/uploads/image.png', $rewritten );
	}

	/**
	 * Resolves parent-relative references against the source route before applying a destination prefix.
	 */
	public function test_resolves_parent_relative_urls_inside_project_prefix(): void {
		$html = '<a href="../sibling/">Sibling</a><img src="../images/page.svg"><div style="background:url(../images/background.svg)"></div>';

		$rewritten = UrlRewriter::get_instance()->rewrite_html(
			$html,
			'https://author.test/wordpress/',
			'https://static.test/project/',
			'https://author.test/wordpress/section/current/'
		);

		$this->assertStringContainsString( 'https://static.test/project/section/sibling/', $rewritten );
		$this->assertStringContainsString( 'https://static.test/project/section/images/page.svg', $rewritten );
		$this->assertStringContainsString( 'https://static.test/project/section/images/background.svg', $rewritten );
		$this->assertStringNotContainsString( 'https://static.test/project/../', $rewritten );
	}

	/**
	 * Confirms a URL for the source installation root maps to the destination root.
	 */
	public function test_rewrites_source_installation_root_to_destination_root(): void {
		$rewritten = UrlRewriter::get_instance()->rewrite_html( '<a href="http://author.test/wordpress">Home</a>', 'http://author.test/wordpress/', 'https://static.test/project/' );

		$this->assertStringContainsString( 'https://static.test/project/', $rewritten );
		$this->assertStringNotContainsString( 'https://static.test/project/wordpress', $rewritten );
	}

	/**
	 * Confirms query-only URLs remain relative and data URLs in source sets are preserved.
	 */
	public function test_preserves_query_only_urls_and_data_source_sets(): void {
		$html = '<a href="?page=2">Next</a><a href="HTTP://author.test/about/">About</a><img srcset="data:image/svg+xml,%3Csvg 1x, /local.png 2x">';

		$rewritten = UrlRewriter::get_instance()->rewrite_html( $html, 'http://author.test/', 'https://static.test/project/' );

		$this->assertStringContainsString( 'href="?page=2"', $rewritten );
		$this->assertStringContainsString( 'https://static.test/project/about/', $rewritten );
		$this->assertStringContainsString( 'srcset="data:image/svg+xml,%3Csvg 1x, /local.png 2x"', $rewritten );
	}

	/**
	 * Keeps ampersands in feed content and addresses, so the feed stays well-formed XML.
	 */
	public function test_keeps_ampersands_in_xml(): void {
		$xml = '<rss xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel><link>http://author.test/?a=1&amp;b=2</link>'
			. '<item><content:encoded><![CDATA[<p>Fish &amp;amp; chips</p><script>if ( a && b ) {}</script>]]></content:encoded></item></channel></rss>';

		$rewritten = UrlRewriter::get_instance()->rewrite_xml( $xml, 'http://author.test/', 'https://pages.test/' );

		$document = new \DOMDocument();
		$this->assertTrue( $document->loadXML( $rewritten ) );
		$this->assertSame( 'https://pages.test/?a=1&b=2', $document->getElementsByTagName( 'link' )->item( 0 )->textContent );
		$content = $document->getElementsByTagName( 'encoded' )->item( 0 )->textContent;
		$this->assertStringContainsString( 'if ( a && b ) {}', $content );
		$this->assertStringContainsString( 'Fish &amp;amp; chips', $content );
	}

	/**
	 * Maps a subdirectory install's path to the destination in scripts and styles, in plain and JSON-escaped URLs.
	 *
	 * @param string $input    Code naming the source site.
	 * @param string $expected Code naming the destination.
	 */
	#[DataProvider( 'embedded_url_provider' )]
	public function test_rewrites_embedded_urls_from_a_subdirectory_source( string $input, string $expected ): void {
		foreach ( array( 'script', 'style' ) as $tag ) {
			$rewritten = UrlRewriter::get_instance()->rewrite_html( "<{$tag}>{$input}</{$tag}>", 'https://ex.test/blog/', 'https://example.com/' );

			$this->assertStringContainsString( "<{$tag}>{$expected}</{$tag}>", $rewritten );
		}
	}

	/**
	 * Provides embedded URL spellings with their rewritten forms.
	 *
	 * @return array<string, array{string, string}> Input and expected code.
	 */
	public static function embedded_url_provider(): array {
		return array(
			'source map comment'  => array( '/*# sourceURL=https://ex.test/blog/wp-includes/a.min.css */', '/*# sourceURL=https://example.com/wp-includes/a.min.css */' ),
			'plain'               => array( 'var a="https://ex.test/blog/wp-includes/e.js";', 'var a="https://example.com/wp-includes/e.js";' ),
			'JSON-escaped'        => array( 'var b="https:\/\/ex.test\/blog\/wp-includes\/e.js";', 'var b="https:\/\/example.com\/wp-includes\/e.js";' ),
			'doubly escaped'      => array( 'var c="https:\\\/\\\/ex.test\\\/blog\\\/x";', 'var c="https:\\\/\\\/example.com\\\/x";' ),
			'other scheme'        => array( 'var d="http:\/\/ex.test\/blog\/";', 'var d="https:\/\/example.com\/";' ),
			'site root'           => array( 'var e="https://ex.test/blog";', 'var e="https://example.com";' ),
			'similar path'        => array( 'var f="https://ex.test/blogroll";', 'var f="https://example.com/blogroll";' ),
			'sentence'            => array( '/* See https://ex.test/blog. */', '/* See https://example.com. */' ),
			'other host and port' => array( 'var g=["https://ex.test.evil/blog/","https:\/\/ex.test:8080\/blog\/"];', 'var g=["https://ex.test.evil/blog/","https:\/\/ex.test:8080\/blog\/"];' ),
		);
	}
}
