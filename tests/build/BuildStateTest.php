<?php
/**
 * Tests the saved state of a build.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\Build\BuildState;

/**
 * Verifies that a build can continue from what was stored.
 */
final class BuildStateTest extends TestCase {
	/**
	 * Restores every property, including the asset queue, after a JSON round trip.
	 */
	public function test_survives_a_json_round_trip(): void {
		$state        = new BuildState();
		$state->phase = 'render';
		$state->next  = 3;
		$state->queue = array(
			array(
				'url'  => 'https://example.org/',
				'path' => 'index.html',
			),
		);
		$state->assets->add( 'https://example.org/a.css', false, 'index.html' );
		$state->assets->copied['logo.png'] = true;
		$state->add_failure( 'unexpected_status', '/a/', 'a/index.html', 500 );

		$restored = BuildState::from_array( json_decode( (string) json_encode( $state->to_array() ), true ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- WordPress is not loaded in unit tests.

		$this->assertEquals( $state, $restored );
		$this->assertTrue( $restored->assets->has_pending() );
	}

	/**
	 * A second page with the same failure is added to it rather than reported again.
	 */
	public function test_merges_repeated_failures(): void {
		$state = new BuildState();
		$state->add_failure( 'asset_request_failed', 'a.png', 'index.html' );
		$state->add_failure( 'asset_request_failed', 'a.png', 'about/index.html' );
		$state->add_failure( 'asset_request_failed', 'a.png', 'index.html' );

		$this->assertCount( 1, $state->failures );
		$this->assertSame( array( 'index.html', 'about/index.html' ), reset( $state->failures )['routes'] );
	}
}
