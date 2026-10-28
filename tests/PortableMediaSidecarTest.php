<?php
/**
 * Tests portable media sidecar parsing and serialization.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\PortableSource\PortableMediaSidecar;

/** Verifies that sidecars carry metadata while their adjacent filename supplies the path. */
final class PortableMediaSidecarTest extends TestCase {
	/** Confirms the media path comes from the adjacent asset filename. */
	public function test_round_trips_metadata_and_derives_path_from_filename(): void {
		$sidecar = new PortableMediaSidecar();
		$record  = array(
			'id'          => '11111111-1111-4111-8111-111111111111',
			'path'        => 'images/diagram.png',
			'altText'     => 'Architecture diagram',
			'caption'     => 'Service overview',
			'description' => 'A diagram of the service boundaries.',
		);
		$parsed  = $sidecar->parse( $sidecar->serialize( $record ), $record['path'] );

		$this->assertSame( $record, $parsed );
		$this->assertStringNotContainsString( '"path"', $sidecar->serialize( $record ) );
	}

	/** Rejects sidecar fields that could contradict the filename-based path contract. */
	public function test_rejects_unknown_metadata_fields(): void {
		$this->expectException( \InvalidArgumentException::class );
		( new PortableMediaSidecar() )->parse(
			'{"formatVersion":1,"id":"11111111-1111-4111-8111-111111111111","path":"images/diagram.png"}',
			'images/diagram.png'
		);
	}
}
