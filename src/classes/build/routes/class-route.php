<?php
/**
 * A page, feed, or file the build renders into static output.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Pairs a route's source URL with its output path and the few ways rendering it differs from a normal page.
 */
final readonly class Route {
	/**
	 * Creates a route.
	 *
	 * @param string      $url          Public WordPress URL of the route.
	 * @param string      $path         Static output path, relative to the build directory.
	 * @param string|null $feed_alias   Static XML file that also receives a feed's content, for hosts that serve directory indexes as HTML.
	 * @param string|null $fetch_url    URL to request when it differs from the public one, such as a robots.txt query form.
	 * @param bool        $optional     Whether a missing route is a warning instead of a failed build.
	 * @param bool        $expected_404 Whether WordPress is expected to answer with a 404 status.
	 */
	public function __construct(
		public string $url,
		public string $path,
		public ?string $feed_alias = null,
		public ?string $fetch_url = null,
		public bool $optional = false,
		public bool $expected_404 = false
	) {}
}
