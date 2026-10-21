<?php
/**
 * Tests the shared singleton trait.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/class-singletonprobe.php';

/**
 * Verifies singleton instance lifecycle behavior.
 */
final class SingletonTest extends TestCase {
	/**
	 * Confirms that repeated access returns the same object.
	 */
	public function test_get_instance_returns_same_instance(): void {
		$this->assertSame( SingletonProbe::get_instance(), SingletonProbe::get_instance() );
	}
}

/**
 * Minimal service used to exercise the singleton trait.
 */
