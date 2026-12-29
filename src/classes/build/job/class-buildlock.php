<?php
/**
 * Keeps admin builds from running on top of each other.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Held while one build step, start, or cancellation runs, or while theme or plugin files change.
 *
 * WP-Cron and the dashboard's progress requests both move a build forward, so a step needs to be exclusive.
 */
final class BuildLock extends ProcessLock {
	/** Lock name; core stores it in the option `staticberg_build.lock`. */
	protected const NAME = 'staticberg_build';

	/** Longer than one step can take: its time budget plus one request's 30-second timeout. */
	protected const EXPIRY = 2 * MINUTE_IN_SECONDS;
}
