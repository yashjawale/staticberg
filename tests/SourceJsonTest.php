<?php
/**
 * Tests the versioned JSON source files.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\Source\SourceException;
use Staticberg\Source\SourceJson;

/**
 * Verifies deterministic encoding and strict decoding.
 */
final class SourceJsonTest extends TestCase {
	/**
	 * Writes readable, versioned, newline-terminated JSON.
	 */
	public function test_encodes_deterministically_with_format_version(): void {
		$json = SourceJson::encode( array( 'site' => array( 'title' => 'Café / "News"' ) ) );

		$this->assertSame( "{\n    \"formatVersion\": 1,\n    \"site\": {\n        \"title\": \"Café / \\\"News\\\"\"\n    }\n}\n", $json );
		$this->assertSame( array( 'site' => array( 'title' => 'Café / "News"' ) ), SourceJson::decode( $json, '.staticberg/site.json' ) );
	}

	/**
	 * Rejects malformed, non-object, and wrongly versioned files naming the file.
	 */
	public function test_decode_rejects_invalid_files(): void {
		foreach ( array( '{', '[1]', '"x"', '{}', '{"formatVersion":2}', '{"formatVersion":"1"}' ) as $json ) {
			try {
				SourceJson::decode( $json, '.staticberg/site.json' );
				$this->fail( 'Expected invalid JSON to be rejected: ' . $json );
			} catch ( SourceException $exception ) {
				$this->assertSame( 'invalid_file', $exception->get_error_code() );
				$this->assertStringStartsWith( '.staticberg/site.json', $exception->getMessage() );
			}
		}
	}
}
