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
}
