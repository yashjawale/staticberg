<?php
/**
 * Tests removal of the authoring address from block markup.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\Source\SiteLinks;

/**
 * Verifies same-site absolute links become root-relative and other links stay put.
 */
final class SiteLinksTest extends TestCase {
	/**
	 * Converts quoted same-site links, with or without a path, scheme, or query.
	 */
	public function test_makes_same_site_links_root_relative(): void {
		$content = '<a href="https://author.test/about/">a</a><a href=\'http://author.test\'>b</a><a href="//author.test/x?y=1#z">c</a><p style="background:url(https://author.test/i.png)">';

		$this->assertSame(
			'<a href="/about/">a</a><a href=\'/\'>b</a><a href="/x?y=1#z">c</a><p style="background:url(/i.png)">',
			SiteLinks::to_portable( $content, 'https://author.test/' )
		);
	}

	/**
	 * Strips an installation subdirectory along with the host.
	 */
	public function test_strips_installation_path(): void {
		$this->assertSame(
			'<a href="/about/">a</a><a href="https://author.test/blogger/">b</a>',
			SiteLinks::to_portable( '<a href="https://author.test/blog/about/">a</a><a href="https://author.test/blogger/">b</a>', 'https://author.test/blog' )
		);
	}

	/**
	 * Leaves look-alike hosts, other ports, and visible text untouched.
	 */
	public function test_leaves_other_hosts_and_visible_text(): void {
		$content = '<a href="https://author.test.evil.com/">a</a><a href="https://author.test:8080/">b</a><a href="https://other.test/">c</a><p>https://author.test/about/</p>';

		$this->assertSame( $content, SiteLinks::to_portable( $content, 'https://author.test/' ) );
	}

	/**
	 * Adds the folder of a subdirectory install to every kind of link, and export removes it again.
	 */
	public function test_round_trips_links_below_an_installation_folder(): void {
		$portable  = '<!-- wp:navigation-link {"label":"About","url":"/about/"} /-->'
			. '<!-- wp:cover {"url":"/i.png","style":{"css":"background:url(\"/c.png\")"}} -->'
			. '<p><a href="/about/?a=1#b">a</a> <a data-note="1 > 0" href=\'/\'>b</a></p>'
			. '<img src="/i.png" srcset="/i.png 1x, /i2.png 2x" alt=""><video poster="/p.jpg"></video>'
			. '<form action="/go/"></form><div style="background-image:url(/b.png), url(&quot;/q.png&quot;)"></div>'
			. '<!-- /wp:cover -->';
		$installed = str_replace(
			array( '"/', '\'/', '(/', '&quot;/', ' /i2.png' ),
			array( '"/wp/', '\'/wp/', '(/wp/', '&quot;/wp/', ' /wp/i2.png' ),
			$portable
		);

		$this->assertSame( $installed, SiteLinks::to_wordpress( $portable, 'https://author.test/wp/' ) );
		$this->assertSame( $portable, SiteLinks::to_portable( $installed, 'https://author.test/wp' ) );
	}

	/**
	 * Changes nothing for a site at the domain root, and never touches other hosts, fragments, relative links, or text.
	 */
	public function test_leaves_what_is_not_a_root_relative_link(): void {
		$content = '<a href="//other.test/x">a</a><a href="#top">b</a><a href="page/">c</a><a href="https://other.test/y">d</a>'
			. '<p>Open "/etc/hosts" (/usr/bin) or url(/x).</p><pre>&lt;a href="/x"&gt;</pre>'
			. '<!-- wp:code {"label":"/x"} -->';

		$this->assertSame( $content, SiteLinks::to_wordpress( $content, 'https://author.test/wp/' ) );
		$this->assertSame( '<a href="/x/">a</a>', SiteLinks::to_wordpress( '<a href="/x/">a</a>', 'https://author.test/' ) );
	}

	/**
	 * Removes only a whole folder name, and only once from a link whose address repeats it.
	 */
	public function test_removes_the_installation_folder_exactly_once(): void {
		$this->assertSame(
			'<a href="/blogger/">a</a><a href="/">b</a><a href="/?p=1">c</a><a href="/blog/">d</a><a href="/blog/x">e</a><a href="/news/">f</a>',
			SiteLinks::to_portable(
				'<a href="/blogger/">a</a><a href="/blog">b</a><a href="/blog?p=1">c</a><a href="/blog/blog/">d</a><a href="https://author.test/blog/blog/x">e</a><a href="/blog/news/">f</a>',
				'https://author.test/blog'
			)
		);
	}

	/**
	 * Converts the URLs of global styles, including CSS with escaped quotes.
	 */
	public function test_converts_global_styles(): void {
		$portable  = '{"url": "/i.png", "css": "a{background:url(\"/c.png\")}", "fontFamily": "/x"}';
		$installed = '{"url": "/wp/i.png", "css": "a{background:url(\"/wp/c.png\")}", "fontFamily": "/x"}';

		$this->assertSame( $installed, SiteLinks::json_to_wordpress( $portable, 'https://author.test/wp' ) );
		$this->assertSame( $portable, SiteLinks::json_to_portable( $installed, 'https://author.test/wp' ) );
	}
}
