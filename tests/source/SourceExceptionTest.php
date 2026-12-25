<?php
/**
 * Tests how source failures are worded for a screen.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Staticberg\Source\SourceException;

/**
 * Verifies that screens never show server paths and name a source path once.
 */
final class SourceExceptionTest extends TestCase {
	/**
	 * Lists paths and whether a screen may show them.
	 *
	 * @return array<string, array{string, bool}> Path and whether it is shown.
	 */
	public static function paths(): array {
		return array(
			'source file'   => array( 'content/posts/hello.html', true ),
			'URL'           => array( 'https://github.com/owner/theme', true ),
			'Unix path'     => array( '/var/www/html/wp-content/uploads/staticberg-private-x/import/a.zip', false ),
			'Windows path'  => array( 'C:\\sites\\uploads\\a.zip', false ),
			'network share' => array( '\\\\server\\uploads\\a.zip', false ),
			'stream'        => array( 's3://bucket/uploads/a.png', false ),
		);
	}

	/**
	 * Shows a source path or URL in front of the message, and drops a server path.
	 *
	 * @param string $path  Path the failure refers to.
	 * @param bool   $shown Whether the screen may show it.
	 */
	#[DataProvider( 'paths' )]
	public function test_screen_message_hides_server_paths( string $path, bool $shown ): void {
		$exception = SourceException::create( 'io_error', 'Something failed.', $path );

		$this->assertSame( $shown ? $path . ': Something failed.' : 'Something failed.', $exception->get_screen_message() );
		// The command line keeps the full path, which helps whoever runs it.
		$this->assertSame( $path . ': Something failed.', $exception->getMessage() );
	}
}
