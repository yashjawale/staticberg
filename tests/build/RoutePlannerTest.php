<?php
/**
 * Tests mapping WordPress routes to static output paths.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Staticberg\Build\RenderException;
use Staticberg\Build\RoutePlanner;

/**
 * Verifies route mapping, project subdirectories, and unsafe route rejection.
 */
final class RoutePlannerTest extends TestCase {
	/**
	 * Maps the homepage, nested pages, and dated posts to directory index files.
	 */
	public function test_maps_routes_to_directory_index_files(): void {
		$routes = ( new RoutePlanner() )->plan(
			'https://author.test/',
			array(
				'https://author.test/',
				'https://author.test/about/team/',
				'https://author.test/2026/10/hello-world/',
			)
		);

		$this->assertSame(
			array( 'index.html', 'about/team/index.html', '2026/10/hello-world/index.html' ),
			array_column( $routes, 'path' )
		);
	}

	/**
	 * Removes the WordPress installation prefix from emitted paths.
	 */
	public function test_maps_routes_for_wordpress_installed_in_subdirectory(): void {
		$routes = ( new RoutePlanner() )->plan(
			'https://author.test/wordpress/',
			array( 'https://author.test/wordpress/', 'https://author.test/wordpress/about/' )
		);

		$this->assertSame( array( 'index.html', 'about/index.html' ), array_column( $routes, 'path' ) );
	}

	/**
	 * Writes sitemap endpoints as XML files instead of directory index pages.
	 */
	public function test_preserves_xml_file_routes(): void {
		$routes = ( new RoutePlanner() )->plan(
			'https://author.test/',
			array( 'https://author.test/wp-sitemap.xml', 'https://author.test/wp-sitemap-posts-post-1.xml' )
		);

		$this->assertSame( array( 'wp-sitemap.xml', 'wp-sitemap-posts-post-1.xml' ), array_column( $routes, 'path' ) );
	}

	/**
	 * Keeps robots.txt at the site's root as a plain-text file.
	 */
	public function test_preserves_robots_text_file_route(): void {
		$routes = ( new RoutePlanner() )->plan( 'https://author.test/', array( 'https://author.test/robots.txt' ) );

		$this->assertSame( 'robots.txt', $routes[0]['path'] );
	}

	/**
	 * Fetches robots.txt by query where WordPress adds no rewrite rule for it: under a path, or with plain permalinks.
	 */
	public function test_robots_text_needs_the_query_form_without_a_rewrite_rule(): void {
		$this->assertFalse( RoutePlanner::needs_robots_query( 'https://author.test/', '/%postname%/' ) );
		$this->assertFalse( RoutePlanner::needs_robots_query( 'https://author.test', '/%postname%/' ) );
		$this->assertTrue( RoutePlanner::needs_robots_query( 'https://author.test/blog/', '/%postname%/' ) );
		$this->assertTrue( RoutePlanner::needs_robots_query( 'https://author.test/', '' ) );
	}

	/**
	 * Gives query-style pagination stable directory routes for static hosts.
	 */
	public function test_maps_query_style_pagination_to_static_page_routes(): void {
		$routes = ( new RoutePlanner() )->plan(
			'https://author.test/',
			array( 'https://author.test/?paged=2', 'https://author.test/category/news/?paged=3' )
		);

		$this->assertSame( array( 'page/2/index.html', 'category/news/page/3/index.html' ), array_column( $routes, 'path' ) );
	}

	/**
	 * Rejects routes that escape the output root.
	 */
	public function test_rejects_path_traversal_routes(): void {
		$this->assert_render_error( 'unsafe_route_path', static fn() => ( new RoutePlanner() )->plan( 'https://author.test/', array( 'https://author.test/%2e%2e/private/' ) ) );
	}

	/**
	 * Rejects routes on another host rather than silently exporting them.
	 */
	public function test_rejects_external_routes(): void {
		$this->assert_render_error( 'route_outside_site', static fn() => ( new RoutePlanner() )->plan( 'https://author.test/', array( 'https://external.test/page/' ) ) );
	}

	/**
	 * Rejects distinct route URLs that normalize to the same output file.
	 */
	public function test_rejects_output_path_collisions(): void {
		$this->assert_render_error(
			'route_collision',
			static fn() => ( new RoutePlanner() )->plan(
				'https://author.test/',
				array( 'https://author.test/about', 'https://author.test/about/' )
			)
		);
	}

	/**
	 * Asserts that a call fails with a RenderException carrying the given code.
	 *
	 * @param string   $error_code Expected stable error code.
	 * @param \Closure $call       Call expected to throw.
	 */
	private function assert_render_error( string $error_code, \Closure $call ): void {
		try {
			$call();
		} catch ( RenderException $exception ) {
			$this->assertSame( $error_code, $exception->get_error_code() );
			return;
		}
		$this->fail( 'Expected a RenderException with code ' . $error_code . '.' );
	}

	/**
	 * Treats URLs that cannot be routes as absent rather than as failures, so feed and sitemap filters can drop them.
	 *
	 * @param string $url URL that does not map to an exported route.
	 */
	#[DataProvider( 'unroutable_urls' )]
	public function test_plan_one_returns_null_for_unroutable_urls( string $url ): void {
		$this->assertNull( ( new RoutePlanner() )->plan_one( 'https://author.test/', $url ) );
	}

	/**
	 * Maps a routable URL to the same record `plan()` produces, ignoring surrounding whitespace from XML text nodes.
	 */
	public function test_plan_one_maps_a_routable_url(): void {
		$this->assertSame(
			array(
				'url'  => 'https://author.test/about/',
				'path' => 'about/index.html',
			),
			( new RoutePlanner() )->plan_one( 'https://author.test/', "  https://author.test/about/\n" )
		);
	}

	/**
	 * Lists URLs that are empty, external, or unsafe.
	 *
	 * @return array<string, array{string}> URL cases.
	 */
	public static function unroutable_urls(): array {
		return array(
			'empty'    => array( '' ),
			'blank'    => array( "  \n" ),
			'external' => array( 'https://elsewhere.test/about/' ),
			'unsafe'   => array( 'https://author.test/a/../b/' ),
		);
	}

	/**
	 * Turns output paths back into the addresses that links use.
	 */
	public function test_names_the_address_of_an_output_path(): void {
		$this->assertSame( '/', RoutePlanner::address( 'index.html' ) );
		$this->assertSame( '/about/', RoutePlanner::address( 'about/index.html' ) );
		$this->assertSame( '/404.html', RoutePlanner::address( '404.html' ) );
		$this->assertSame( '/my-index.html', RoutePlanner::address( 'my-index.html' ) );
	}
}
