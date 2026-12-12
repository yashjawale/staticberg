<?php
/**
 * Tests validation of a finished static build.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use Staticberg\Build\OutputValidator;
use Staticberg\Build\RenderException;

require_once dirname( __DIR__ ) . '/source/class-sourcefilestestcase.php';

/**
 * Verifies that broken output is reported by code and file, and that sound output is not.
 */
final class OutputValidatorTest extends SourceFilesTestCase {
	/**
	 * Writes the two files every build must have, each linking to the other and to a stylesheet.
	 *
	 * @param string $prefix URL prefix the links carry, such as `/project`.
	 */
	private function put_site( string $prefix = '' ): void {
		$head = '<link rel="stylesheet" href="' . $prefix . '/style.css"><link rel="canonical" href="' . $prefix . '/">'; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Static fixture markup for the validator, never output by WordPress.
		$this->put( 'site/index.html', '<html><head>' . $head . '</head><body><a href="' . $prefix . '/about/">About</a><img src="' . $prefix . '/logo.png"></body></html>' );
		$this->put( 'site/404.html', '<html><head>' . $head . '</head><body><a href="' . $prefix . '/">Home</a></body></html>' );
		$this->put( 'site/about/index.html', '<html><body><a href="../">Home</a><a href="' . $prefix . '/about">Here</a></body></html>' );
		$this->put( 'site/style.css', 'body { background: url("logo.png"); }' );
		$this->put( 'site/logo.png', 'png' );
	}

	/**
	 * Validates the site directory.
	 *
	 * @param string   $destination Destination URL.
	 * @param string[] $authoring   Authoring URLs.
	 * @return list<array{code: string, path: string, target: string}> Findings.
	 */
	private function validate( string $destination = 'https://example.org/', array $authoring = array() ): array {
		return ( new OutputValidator() )->validate( $this->directory . '/site', $destination, $authoring );
	}

	/**
	 * Accepts a complete site at the domain root.
	 */
	public function test_accepts_a_sound_site_at_the_root(): void {
		$this->put_site();

		$this->assertSame( array(), $this->validate() );
	}

	/**
	 * Accepts a complete site under a project path, including relative links and a directory link without its slash.
	 */
	public function test_accepts_a_sound_site_under_a_project_path(): void {
		$this->put_site( '/project' );

		$this->assertSame( array(), $this->validate( 'https://example.org/project/' ) );
	}

	/**
	 * Reports a link that points at a page which was not exported.
	 */
	public function test_reports_a_broken_link(): void {
		$this->put_site();
		$this->put( 'site/index.html', '<a href="/missing/">Gone</a><a href="/about/">About</a>' );

		$this->assertSame(
			array(
				array(
					'code'   => 'broken_link',
					'path'   => 'index.html',
					'target' => '/missing/',
				),
			),
			$this->validate()
		);
	}

	/**
	 * Reports a missing image, a missing stylesheet, and a missing file named inside CSS.
	 */
	public function test_reports_missing_assets(): void {
		$this->put_site();
		$this->put( 'site/index.html', '<link rel="stylesheet" href="/gone.css"><img src="/gone.png" srcset="/gone-2x.png 2x">' ); // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Static fixture markup for the validator, never output by WordPress.
		$this->put( 'site/style.css', '@font-face { src: url(fonts/gone.woff2); }' );

		$targets = array_column( $this->validate(), 'target', 'target' );
		ksort( $targets );

		$this->assertSame( array( '/gone-2x.png', '/gone.css', '/gone.png', 'fonts/gone.woff2' ), array_keys( $targets ) );
	}

	/**
	 * Requires the homepage and the 404 page.
	 */
	public function test_requires_the_homepage_and_the_not_found_page(): void {
		$this->put( 'site/other/index.html', '<p>Other</p>' );

		$this->assertSame(
			array( 'index.html', '404.html' ),
			array_column( $this->validate(), 'path' )
		);
		$this->assertSame( 'missing_page', $this->validate()[0]['code'] );
	}

	/**
	 * Reports a root-relative link that ignores the project path, which would 404 on GitHub Pages.
	 */
	public function test_reports_a_link_outside_the_project_path(): void {
		$this->put_site( '/project' );
		$this->put( 'site/index.html', '<a href="/about/">About</a><a href="https://example.org/elsewhere/">Other site section</a>' );

		$this->assertSame(
			array(
				array(
					'code'   => 'outside_base_path',
					'path'   => 'index.html',
					'target' => '/about/',
				),
			),
			$this->validate( 'https://example.org/project/' )
		);
	}

	/**
	 * Leaves external, non-web, and fragment-only references alone.
	 */
	public function test_ignores_external_and_non_navigational_references(): void {
		$this->put_site();
		$this->put( 'site/index.html', '<a href="https://other.example/x">Out</a><a href="mailto:a@b.c">Mail</a><a href="tel:1">Tel</a><a href="#top">Top</a><a href="javascript:void(0)">JS</a><img src="data:image/png;base64,AA"><a href="//cdn.example/x">CDN</a>' );

		$this->assertSame( array(), $this->validate() );
	}

	/**
	 * Resolves percent-encoded names and query strings the way a static host would.
	 */
	public function test_resolves_encoded_paths_and_ignores_queries(): void {
		$this->put_site();
		$this->put( "site/caf\u{e9}/index.html", '<p>Cafe</p>' );
		$this->put( 'site/index.html', '<a href="/caf%C3%A9/">Cafe</a><a href="/about/?utm=1#x">About</a>' );

		$this->assertSame( array(), $this->validate() );
	}

	/**
	 * Reports sitemap and feed URLs that point at files the build did not write.
	 */
	public function test_reports_broken_sitemap_and_feed_urls(): void {
		$this->put_site();
		$this->put( 'site/wp-sitemap.xml', '<urlset><url><loc>https://example.org/about/</loc></url><url><loc>https://example.org/nope/</loc></url></urlset>' );
		$this->put( 'site/feed.xml', '<rss xmlns:atom="http://www.w3.org/2005/Atom"><channel><link>https://example.org/</link><atom:link href="https://example.org/feed-gone.xml" rel="self"/></channel></rss>' );

		$this->assertSame(
			array( 'https://example.org/feed-gone.xml', 'https://example.org/nope/' ),
			array_column( $this->validate(), 'target' )
		);
	}

	/**
	 * Does not treat REST, oEmbed, or comment-feed advertisements as broken links, which no visitor follows.
	 */
	public function test_ignores_api_alternates_and_comment_feed_links(): void {
		$this->put_site();
		$this->put( 'site/index.html', '<link rel="alternate" type="application/json" href="/wp-json/wp/v2/pages/1"><link rel="alternate" type="application/json+oembed" href="/wp-json/oembed/1.0/embed?url=x"><a href="/about/">About</a>' );
		$this->put( 'site/feed-atom.xml', '<feed xmlns="http://www.w3.org/2005/Atom"><link rel="self" href="https://example.org/about/"/><entry><link rel="replies" href="https://example.org/about/feed/atom/"/></entry></feed>' );

		$this->assertSame( array(), $this->validate() );
	}

	/**
	 * Still checks an alternate link that names a page or feed.
	 */
	public function test_checks_page_and_feed_alternates(): void {
		$this->put_site();
		$this->put( 'site/index.html', '<link rel="alternate" type="application/rss+xml" href="/feed-gone.xml">' );

		$this->assertSame( array( '/feed-gone.xml' ), array_column( $this->validate(), 'target' ) );
	}

	/**
	 * Reports XML that is not well formed.
	 */
	public function test_reports_malformed_xml(): void {
		$this->put_site();
		$this->put( 'site/feed.xml', '<rss><channel>' );

		$this->assertSame(
			array(
				array(
					'code'   => 'invalid_xml',
					'path'   => 'feed.xml',
					'target' => '',
				),
			),
			$this->validate()
		);
	}

	/**
	 * Finds the authoring URL in plain and JSON-escaped form, and ignores one that is also the destination.
	 */
	public function test_reports_leftover_authoring_urls(): void {
		$this->put_site();
		$this->put( 'site/about/index.html', '<script>var a = "http:\/\/localhost:8890\/wp-json\/";</script>' );
		$this->put( 'site/feed.xml', '<rss><channel><generator>http://localhost:8890/?v=7</generator></channel></rss>' );

		$findings = $this->validate( 'https://example.org/', array( 'http://localhost:8890', 'http://localhost:8890/' ) );

		$this->assertSame( array( 'about/index.html', 'feed.xml' ), array_column( $findings, 'path' ) );
		$this->assertSame( array( 'authoring_url_present', 'authoring_url_present' ), array_column( $findings, 'code' ) );
		$this->assertSame( array(), $this->validate( 'http://localhost:8890/', array( 'http://localhost:8890' ) ), 'A destination equal to the authoring site cannot be told apart from a correct URL.' );
	}

	/**
	 * Refuses to judge a destination that is not an absolute URL.
	 */
	public function test_rejects_an_invalid_destination(): void {
		$this->put_site();

		try {
			$this->validate( '/relative/' );
			$this->fail( 'A relative destination must be rejected.' );
		} catch ( RenderException $exception ) {
			$this->assertSame( 'invalid_destination_url', $exception->get_error_code() );
		}
	}

	/**
	 * Refuses a directory that does not exist, which would otherwise look like an empty and failing site.
	 */
	public function test_rejects_a_missing_output_directory(): void {
		try {
			$this->validate();
			$this->fail( 'A missing directory must be rejected.' );
		} catch ( RenderException $exception ) {
			$this->assertSame( 'invalid_output_path', $exception->get_error_code() );
		}
	}

	/**
	 * Treats a symlink in the output as a defect rather than following it.
	 */
	public function test_rejects_a_symlink_in_the_output(): void {
		$this->put_site();
		$this->put( 'outside.txt', 'private' );
		symlink( $this->directory . '/outside.txt', $this->directory . '/site/leak.txt' );

		try {
			$this->validate();
			$this->fail( 'A symlink must be rejected.' );
		} catch ( RenderException $exception ) {
			$this->assertSame( 'invalid_output_path', $exception->get_error_code() );
		}
	}
}
