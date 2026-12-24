<?php
/**
 * The assets a build still has to copy, and what happened to the ones it has handled.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Plain data that lets asset copying stop after any file and continue in another process.
 */
final class AssetQueue {
	/** Marker for a script-named file that could not be copied; a later required reference retries it. */
	public const UNAVAILABLE = 'unavailable';

	/**
	 * References in the order they were found.
	 *
	 * @var list<array{url: string, optional: bool, page: string}>
	 */
	public array $pending = array();

	/**
	 * Index of the next reference in `$pending`.
	 *
	 * @var int
	 */
	public int $next = 0;

	/**
	 * Outcome by absolute URL: an empty string when handled, or the failure code.
	 *
	 * @var array<string, string>
	 */
	public array $processed = array();

	/**
	 * Copied output paths, as keys in copy order.
	 *
	 * @var array<string, true>
	 */
	public array $copied = array();

	/**
	 * Paths of script-named files that could not be copied, as keys.
	 *
	 * @var array<string, true>
	 */
	public array $unavailable = array();

	/**
	 * Adds a reference found on a page.
	 *
	 * @param string $url      Absolute URL.
	 * @param bool   $optional Whether failing to copy it is only worth a warning.
	 * @param string $page     Output path of the page that needs it, or an empty string.
	 */
	public function add( string $url, bool $optional, string $page ): void {
		$this->pending[] = array(
			'url'      => $url,
			'optional' => $optional,
			'page'     => $page,
		);
	}

	/**
	 * Tells whether references remain.
	 *
	 * @return bool True when {@see AssetCollector::copy_next()} has work to do.
	 */
	public function has_pending(): bool {
		return isset( $this->pending[ $this->next ] );
	}

	/**
	 * Drops handled references so the stored state does not grow with every page.
	 */
	public function compact(): void {
		if ( ! $this->has_pending() ) {
			$this->pending = array();
			$this->next    = 0;
		}
	}

	/**
	 * Converts the queue to plain data.
	 *
	 * @return array<string, array<mixed>|int> Queue by property name.
	 */
	public function to_array(): array {
		return get_object_vars( $this );
	}

	/**
	 * Restores a stored queue.
	 *
	 * @param array<string, array<mixed>|int> $data Value of {@see self::to_array()}.
	 * @return self Restored queue.
	 */
	public static function from_array( array $data ): self {
		$queue = new self();
		foreach ( get_object_vars( $queue ) as $name => $unused ) {
			if ( array_key_exists( $name, $data ) ) {
				$queue->$name = $data[ $name ];
			}
		}

		return $queue;
	}
}
