<?php
/**
 * Tests filtering WordPress sitemap indexes to exported content routes.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\Build\SitemapIndexProcessor;

/**
 * Verifies the generated sitemap only points to post and page sitemap files.
 */
final class SitemapIndexProcessorTest extends TestCase {
	/**
	 * Retains page and post sitemaps and excludes unsupported taxonomy and author sitemaps.
	 */
	public function test_filters_unsupported_sitemap_providers(): void {
		$xml = '<sitemapindex><sitemap><loc>https://author.test/wp-sitemap-posts-post-1.xml</loc></sitemap><sitemap><loc>https://author.test/wp-sitemap-posts-page-1.xml</loc></sitemap><sitemap><loc>https://author.test/wp-sitemap-taxonomies-category-1.xml</loc></sitemap><sitemap><loc>https://author.test/wp-sitemap-users-1.xml</loc></sitemap></sitemapindex>';

		$result = ( new SitemapIndexProcessor() )->process( $xml );

		$this->assertSame(
			array(
				'https://author.test/wp-sitemap-posts-post-1.xml',
				'https://author.test/wp-sitemap-posts-page-1.xml',
			),
			$result['urls']
		);
		$this->assertStringNotContainsString( 'wp-sitemap-users', $result['xml'] );
		$this->assertStringNotContainsString( 'wp-sitemap-taxonomies', $result['xml'] );
	}
}
