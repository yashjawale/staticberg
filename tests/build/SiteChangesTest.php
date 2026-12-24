<?php
/**
 * Tests comparing site snapshots.
 *
 * @package Staticberg\Tests
 */

use PHPUnit\Framework\TestCase;
use Staticberg\Build\SiteChanges;

/**
 * Covers added, edited, removed, and unchanged items.
 */
final class SiteChangesTest extends TestCase {
	/**
	 * Only items that differ are listed, the latest first.
	 */
	public function test_lists_added_edited_and_removed_items(): void {
		$before = array(
			'post:1' => $this->item( 'a', 'post', 'Kept', 10 ),
			'post:2' => $this->item( 'a', 'post', 'Winter birds', 10 ),
			'page:3' => $this->item( 'a', 'page', 'Old page', 10 ),
		);
		$after  = array(
			// Saved again without a change.
			'post:1' => $this->item( 'a', 'post', 'Kept', 99 ),
			'post:2' => $this->item( 'b', 'post', 'Winter birds', 30 ),
			'page:4' => $this->item( 'a', 'page', 'Reading list', 20 ),
			'styles' => $this->item( 'a', 'styles', '' ),
		);

		$this->assertSame(
			array(
				array( 'edited', 'Winter birds' ),
				array( 'added', 'Reading list' ),
				array( 'added', '' ),
				array( 'removed', 'Old page' ),
			),
			array_map(
				static fn( array $change ): array => array( $change['change'], $change['title'] ),
				SiteChanges::between( $before, $after )
			)
		);
	}

	/**
	 * Identical snapshots have no changes.
	 */
	public function test_identical_snapshots_have_no_changes(): void {
		$snapshot = array( 'styles' => $this->item( 'a', 'styles', '' ) );

		$this->assertSame( array(), SiteChanges::between( $snapshot, $snapshot ) );
	}

	/**
	 * Builds one snapshot item.
	 *
	 * @param string $hash  Fingerprint.
	 * @param string $kind  Kind of item.
	 * @param string $title Name.
	 * @param int    $time  Modification time.
	 * @return array{hash: string, kind: string, title: string, time: int} Item.
	 */
	private function item( string $hash, string $kind, string $title, int $time = 0 ): array {
		return array(
			'hash'  => $hash,
			'kind'  => $kind,
			'title' => $title,
			'time'  => $time,
		);
	}
}
