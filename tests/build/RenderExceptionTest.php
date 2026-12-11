<?php
/**
 * Tests renderer exceptions.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\Build\RenderException;

/**
 * Verifies renderer failures retain stable codes.
 */
final class RenderExceptionTest extends TestCase {
	/**
	 * Confirms an exception exposes its machine-readable code.
	 */
	public function test_error_code_is_stable_and_readable(): void {
		$exception = new RenderException( 'render_request_failed', 'Request failed.' );

		$this->assertSame( 'render_request_failed', $exception->get_error_code() );
	}
}
