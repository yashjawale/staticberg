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
		$exception = new RenderException( 'Request failed.', 1 );

		$this->assertSame( '1', $exception->get_error_code() );
	}
}
