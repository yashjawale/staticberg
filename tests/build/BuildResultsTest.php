<?php
/**
 * Tests the grouping of build problems.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\Build\BuildResults;

/**
 * Verifies that repeated findings become one problem in the right category.
 */
final class BuildResultsTest extends TestCase {
	/**
	 * Groups results for a site published under a project path.
	 *
	 * @param array<int, array<string, string>>   $warnings Manifest warnings.
	 * @param array<int, array<string, string>>   $details  Link details.
	 * @param array<string, array<string, mixed>> $failures Failures.
	 * @param array<int, array<string, string>>   $findings Findings.
	 * @return array<int, array<string, mixed>> Groups.
	 */
	private function group( array $warnings = array(), array $details = array(), array $failures = array(), array $findings = array() ): array {
		return ( new BuildResults() )->group( $warnings, $details, $failures, $findings, 'https://example.org/project/' );
	}

	/**
	 * A broken link on every page is one problem that lists a few of them.
	 */
	public function test_groups_a_repeated_broken_link(): void {
		$findings = array();
		for ( $page = 1; $page <= 8; ++$page ) {
			$findings[] = array(
				'code'   => 'broken_link',
				'path'   => "page-{$page}/index.html",
				'target' => 'https://example.org/project/about-us/',
			);
		}
		$groups = $this->group( findings: $findings );

		$this->assertCount( 1, $groups );
		$this->assertSame( '/about-us/', $groups[0]['target'] );
		$this->assertSame( 8, $groups[0]['count'] );
		$this->assertCount( 5, $groups[0]['routes'] );
		$this->assertTrue( BuildResults::has_problems( $groups ) );
	}

	/**
	 * A failed page or file is not reported again as the broken link or missing asset it leaves behind.
	 */
	public function test_reports_a_failure_once(): void {
		$failures = array(
			'unexpected_status|/about/' => array(
				'code'   => 'unexpected_status',
				'target' => '/about/',
				'status' => 500,
				'routes' => array( 'about/index.html' ),
			),
			'asset_request_failed|wp-content/uploads/heron-300x200.jpg' => array(
				'code'   => 'asset_request_failed',
				'target' => 'wp-content/uploads/heron-300x200.jpg',
				'status' => 0,
				'routes' => array( 'winter-birds/index.html' ),
			),
		);
		$findings = array(
			array(
				'code'   => 'broken_link',
				'path'   => 'index.html',
				'target' => 'https://example.org/project/about/',
			),
			array(
				'code'   => 'missing_asset',
				'path'   => 'winter-birds/index.html',
				'target' => 'https://example.org/project/wp-content/uploads/heron.jpg',
			),
		);
		$groups   = $this->group( failures: $failures, findings: $findings );

		$this->assertSame( array( 'asset_request_failed', 'unexpected_status' ), array_column( $groups, 'code' ) );
		$this->assertSame( '/wp-content/uploads/heron.jpg', $groups[0]['target'] );
		$this->assertSame( 500, $groups[1]['status'] );
	}

	/**
	 * Separates what will not work from what the build adjusted, and leaves head metadata out.
	 */
	public function test_separates_unsupported_features_from_adjustments(): void {
		$warnings = array(
			array(
				'code'  => 'unsupported_rest_link',
				'route' => 'index.html',
			),
			array(
				'code'  => 'unsupported_search_link',
				'route' => '404.html',
			),
			array(
				'code'  => 'author_archive_link_removed',
				'route' => 'index.html',
			),
			array(
				'code'  => 'optional_route_not_found',
				'route' => 'feed/index.html',
			),
		);
		$details  = array(
			array(
				'code'   => 'unsupported_rest_link',
				'route'  => 'index.html',
				'target' => '/wp-json/',
				'tag'    => 'link',
			),
			array(
				'code'   => 'unsupported_search_link',
				'route'  => '404.html',
				'target' => '/',
				'tag'    => 'form',
			),
		);
		$groups   = $this->group( $warnings, $details );

		$this->assertSame(
			array(
				array( BuildResults::UNSUPPORTED, 'unsupported_search_link' ),
				array( BuildResults::ADJUSTED, 'author_archive_link_removed' ),
			),
			array_map( static fn( array $group ): array => array( $group['category'], $group['code'] ), $groups )
		);
		$this->assertFalse( BuildResults::has_problems( $groups ) );
	}

	/**
	 * A link that already blocks the download is not repeated as an unsupported feature.
	 */
	public function test_does_not_repeat_a_blocking_link_as_unsupported(): void {
		$warnings = array(
			array(
				'code'  => 'unsupported_rest_link',
				'route' => 'index.html',
			),
		);
		$details  = array(
			array(
				'code'   => 'unsupported_rest_link',
				'route'  => 'index.html',
				'target' => 'https://example.org/project/wp-json/',
				'tag'    => 'a',
			),
		);
		$findings = array(
			array(
				'code'   => 'broken_link',
				'path'   => 'index.html',
				'target' => 'https://example.org/project/wp-json/',
			),
		);

		$this->assertSame( array( 'broken_link' ), array_column( $this->group( $warnings, $details, findings: $findings ), 'code' ) );
	}

	/**
	 * Names each link that will not work, once however many pages have it, and leaves head metadata out.
	 */
	public function test_names_each_unsupported_link(): void {
		$warnings = array();
		$details  = array();
		foreach ( array( 'index.html', 'about/index.html' ) as $route ) {
			foreach ( array(
				'/topics/php/' => 'a',
				'/books/one/'  => 'a',
				'/head-only/'  => 'link',
			) as $target => $tag ) {
				$warning    = array(
					'code'   => 'unsupported_post_type_link',
					'route'  => $route,
					'target' => $target,
				);
				$warnings[] = $warning;
				$details[]  = $warning + array( 'tag' => $tag );
			}
		}

		$groups = $this->group( $warnings, $details );

		$this->assertSame( array( '/books/one/', '/topics/php/' ), array_column( $groups, 'target' ) );
		$this->assertSame( array( 2, 2 ), array_column( $groups, 'count' ) );
	}
}
