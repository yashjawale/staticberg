<?php
/**
 * Maps portable author UUIDs to existing WordPress users.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

/**
 * Requires explicit author mapping so imports never create or select users implicitly.
 */
final class PortableAuthorMapper {
	private const META_KEY = '_staticberg_source_author_id';

	/**
	 * Resolves portable author IDs to WordPress users.
	 *
	 * @param string[] $portable_ids Stable author UUIDs.
	 * @return list<int> WordPress user IDs.
	 * @throws \InvalidArgumentException When an author is unmapped or ambiguous.
	 */
	public function resolve( array $portable_ids ): array {
		if ( 1 < count( $portable_ids ) ) {
			throw new \InvalidArgumentException( 'WordPress content supports one portable author per record.' );
		}
		$result = array();
		foreach ( $portable_ids as $portable_id ) {
			$users = get_users(
				array(
					'fields'     => 'ID',
					'number'     => 2,
					'meta_key'   => self::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Resolve only explicit stable author mappings.
					'meta_value' => $portable_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Resolve only explicit stable author mappings.
				)
			);
			if ( 1 !== count( $users ) ) {
				throw new \InvalidArgumentException( 'A portable author ID must map to exactly one existing WordPress user.' );
			}
			$result[] = (int) $users[0];
		}
		return $result;
	}

	/**
	 * Adds an explicit portable UUID mapping to one existing user.
	 *
	 * @param string $portable_id Portable author UUID.
	 * @param int    $user_id Existing WordPress user ID.
	 * @throws \InvalidArgumentException When the UUID/user is invalid or conflicts.
	 * @throws \RuntimeException When user metadata cannot be saved.
	 */
	public function assign( string $portable_id, int $user_id ): void {
		if ( ! wp_is_uuid( $portable_id, 4 ) || ! get_user_by( 'id', $user_id ) ) {
			throw new \InvalidArgumentException( 'Author mapping requires a portable UUID and an existing WordPress user.' );
		}
		$existing_user     = get_users(
			array(
				'fields'     => 'ID',
				'number'     => 2,
				'meta_key'   => self::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Protect stable author UUID mappings from duplication.
				'meta_value' => $portable_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Protect stable author UUID mappings from duplication.
			)
		);
		$existing_portable = get_user_meta( $user_id, self::META_KEY, true );
		if ( ( ! empty( $existing_user ) && ! in_array( $user_id, array_map( 'intval', $existing_user ), true ) ) || ( '' !== $existing_portable && $existing_portable !== $portable_id ) ) {
			throw new \InvalidArgumentException( 'The requested author mapping conflicts with an existing portable mapping.' );
		}
		if ( ! update_user_meta( $user_id, self::META_KEY, $portable_id ) && get_user_meta( $user_id, self::META_KEY, true ) !== $portable_id ) {
			throw new \RuntimeException( 'The portable author mapping could not be saved.' );
		}
	}

	/**
	 * Returns the portable UUID for an explicitly mapped user.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return string|null Portable UUID or null when unmapped.
	 * @throws \InvalidArgumentException When multiple users share a mapping.
	 */
	public function portable_id( int $user_id ): ?string {
		$portable_id = get_user_meta( $user_id, self::META_KEY, true );
		if ( ! is_string( $portable_id ) || ! wp_is_uuid( $portable_id, 4 ) ) {
			return null;
		}
		$users = get_users(
			array(
				'fields'     => 'ID',
				'number'     => 2,
				'meta_key'   => self::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Verify uniqueness of an explicit stable author mapping.
				'meta_value' => $portable_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Verify uniqueness of an explicit stable author mapping.
			)
		);
		if ( 1 !== count( $users ) || (int) $users[0] !== $user_id ) {
			throw new \InvalidArgumentException( 'A portable author ID maps to multiple WordPress users.' );
		}
		return $portable_id;
	}
}
