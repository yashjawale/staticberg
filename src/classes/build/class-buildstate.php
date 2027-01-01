<?php
/**
 * The saved position of a build that runs in steps.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Holds everything one build needs to continue where it stopped, as plain data that survives a JSON round trip.
 *
 * {@see BuildService} is the only writer. Database IDs in `$sources` are for relating problems to something
 * editable and must never reach the published output.
 */
final class BuildState {
	/**
	 * Public URL the site is built for.
	 *
	 * @var string
	 */
	public string $destination_url = '';

	/**
	 * Directory the site is written to.
	 *
	 * @var string
	 */
	public string $output_dir = '';

	/**
	 * Reachable WordPress endpoint the renderer fetches from.
	 *
	 * @var string
	 */
	public string $request_url = '';

	/**
	 * `discover`, `feeds`, `render`, or `done`.
	 *
	 * @var string
	 */
	public string $phase = 'discover';

	/**
	 * Whether the site gets search; fixed at the start, so a setting changed mid-build cannot mix both.
	 *
	 * @var bool
	 */
	public bool $search = false;

	/**
	 * Whether the search index has been written.
	 *
	 * @var bool
	 */
	public bool $indexed = false;

	/**
	 * Which part of route discovery runs next, see {@see BuildService}.
	 *
	 * @var string
	 */
	public string $discovery_stage = 'content';

	/**
	 * Query page or term offset within the discovery stage.
	 *
	 * @var int
	 */
	public int $discovery_cursor = 0;

	/**
	 * Route URLs discovered so far.
	 *
	 * @var list<string>
	 */
	public array $urls = array();

	/**
	 * What each discovered URL shows, by URL while discovering and by output path afterwards.
	 *
	 * @var array<string, array{type: string, id: int, taxonomy?: string, post_type?: string}>
	 */
	public array $sources = array();

	/**
	 * Planned routes; sitemap indexes append their children while rendering.
	 *
	 * @var list<array<string, mixed>>
	 */
	public array $queue = array();

	/**
	 * Index of the next queue entry for the current phase.
	 *
	 * @var int
	 */
	public int $next = 0;

	/**
	 * Routes written to the output.
	 *
	 * @var list<array<string, mixed>>
	 */
	public array $routes = array();

	/**
	 * Manifest warnings.
	 *
	 * @var list<array{code: string, route: string, target?: string}>
	 */
	public array $warnings = array();

	/**
	 * Which link caused a link warning; kept out of the manifest because a link can name private content.
	 *
	 * @var list<array{code: string, route: string, target: string, tag: string}>
	 */
	public array $link_details = array();

	/**
	 * Pages and assets that could not be built, keyed by code and target so a repeat adds only its page.
	 *
	 * @var array<string, array{code: string, target: string, status: int, routes: list<string>}>
	 */
	public array $failures = array();

	/**
	 * Feed XML file names that will exist.
	 *
	 * @var list<string>
	 */
	public array $feed_aliases = array();

	/**
	 * Optional feed URLs that the site does not have.
	 *
	 * @var array<string, true>
	 */
	public array $missing_feeds = array();

	/**
	 * Feed responses fetched ahead of rendering, by URL.
	 *
	 * @var array<string, array{body: string, content_type: string}>
	 */
	public array $documents = array();

	/**
	 * Assets waiting to be copied, and what happened to the others.
	 *
	 * @var AssetQueue
	 */
	public AssetQueue $assets;

	/** Creates the state of a build that has not started. */
	public function __construct() {
		$this->assets = new AssetQueue();
	}

	/**
	 * Tells whether every route and asset has been processed and the manifest written.
	 *
	 * @return bool True when the build has nothing left to do.
	 */
	public function is_done(): bool {
		return 'done' === $this->phase;
	}

	/**
	 * Records one page or asset that could not be built.
	 *
	 * @param string $code   Stable failure code.
	 * @param string $target Page or file that failed.
	 * @param string $route  Output path of the page that needs it.
	 * @param int    $status HTTP status, or 0 without a response.
	 */
	public function add_failure( string $code, string $target, string $route, int $status = 0 ): void {
		$key = $code . '|' . $target;
		if ( ! isset( $this->failures[ $key ] ) ) {
			$this->failures[ $key ] = array(
				'code'   => $code,
				'target' => $target,
				'status' => $status,
				'routes' => array(),
			);
		}
		if ( ! in_array( $route, $this->failures[ $key ]['routes'], true ) ) {
			$this->failures[ $key ]['routes'][] = $route;
		}
	}

	/**
	 * Converts the state to plain data for storage.
	 *
	 * @return array<string, array<mixed>|int|string> State by property name.
	 */
	public function to_array(): array {
		return array( 'assets' => $this->assets->to_array() ) + get_object_vars( $this );
	}

	/**
	 * Restores stored state.
	 *
	 * @param array<string, array<mixed>|int|string> $data Value of {@see self::to_array()}.
	 * @return self Restored state.
	 */
	public static function from_array( array $data ): self {
		$state = new self();
		foreach ( get_object_vars( $state ) as $name => $unused ) {
			if ( array_key_exists( $name, $data ) && 'assets' !== $name ) {
				$state->$name = $data[ $name ];
			}
		}
		$state->assets = AssetQueue::from_array( (array) ( $data['assets'] ?? array() ) );

		return $state;
	}
}
