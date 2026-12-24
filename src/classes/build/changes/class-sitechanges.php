<?php
/**
 * Compares two site snapshots.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Lists what was added, edited, or removed between two snapshots.
 */
final class SiteChanges {
	/**
	 * Compares snapshots from {@see SiteSnapshot::take()}.
	 *
	 * @param array<string, array{hash: string, kind: string, title: string, time: int}> $before Snapshot of the build.
	 * @param array<string, array{hash: string, kind: string, title: string, time: int}> $after  Current snapshot.
	 * @return list<array{change: string, kind: string, title: string, time: int}> Changes, the latest first;
	 *         removals and items without a time last.
	 */
	public static function between( array $before, array $after ): array {
		$changes = array();
		foreach ( $after as $key => $item ) {
			if ( ! isset( $before[ $key ] ) ) {
				$changes[] = self::change( 'added', $item );
			} elseif ( $before[ $key ]['hash'] !== $item['hash'] ) {
				$changes[] = self::change( 'edited', $item );
			}
		}
		foreach ( array_diff_key( $before, $after ) as $item ) {
			// When it was removed is not known.
			$changes[] = self::change( 'removed', array( 'time' => 0 ) + $item );
		}
		usort( $changes, static fn( array $a, array $b ): int => array( $b['time'], $a['title'] ) <=> array( $a['time'], $b['title'] ) );

		return $changes;
	}

	/**
	 * Describes one change.
	 *
	 * @param string                                                      $change `added`, `edited`, or `removed`.
	 * @param array{hash: string, kind: string, title: string, time: int} $item   Item it happened to.
	 * @return array{change: string, kind: string, title: string, time: int} Change.
	 */
	private static function change( string $change, array $item ): array {
		return array(
			'change' => $change,
			'kind'   => $item['kind'],
			'title'  => $item['title'],
			'time'   => $item['time'],
		);
	}
}
