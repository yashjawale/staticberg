<?php
/**
 * Keeps the steps of a dashboard import from running on top of each other.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

use Staticberg\Build\ProcessLock;

/**
 * Held by every step of an import for as long as it runs, so an import without it was stopped.
 */
final class ImportLock extends ProcessLock {
	/** Lock name; core stores it in the option `staticberg_import.lock`. */
	protected const NAME = 'staticberg_import';

	/** Longer than an import with many downloads takes. */
	protected const EXPIRY = 30 * MINUTE_IN_SECONDS;
}
