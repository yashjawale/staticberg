<?php
/**
 * Singleton test fixture.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use Staticberg\Traits\Singleton;

/**
 * Minimal service used to exercise the singleton trait.
 */
final class SingletonProbe {
	use Singleton;
}
