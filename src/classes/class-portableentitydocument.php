<?php
/**
 * Validates and serializes shared portable source records.
 *
 * @package Staticberg
 */

namespace Staticberg;

/**
 * Defines the initial shared category/tag entity document contract.
 */
final class PortableEntityDocument {
	/**
	 * Validates version-one shared categories and tags.
	 *
	 * @param array<string, mixed> $entities Decoded entities document.
	 * @return array{formatVersion: int, categories: list<array<string, mixed>>, tags: list<array<string, mixed>>} Normalized entity data.
	 * @throws \InvalidArgumentException When fields, IDs, references, or slugs are invalid.
	 */
	public function validate( array $entities ): array {
		$this->assert_keys( $entities, array( 'formatVersion', 'categories', 'tags' ), 'entities.json' );
		if ( 1 !== ( $entities['formatVersion'] ?? null ) ) {
			throw new \InvalidArgumentException( 'entities.json must declare formatVersion 1.' );
		}

		$normalized = array(
			'formatVersion' => 1,
			'categories'    => array(),
			'tags'          => array(),
		);
		$ids        = array();
		$slugs      = array(
			'categories' => array(),
			'tags'       => array(),
		);
		foreach ( array( 'categories', 'tags' ) as $collection ) {
			$records = $entities[ $collection ] ?? array();
			if ( ! is_array( $records ) || ! array_is_list( $records ) ) {
				throw new \InvalidArgumentException( sprintf( 'The %s entity collection must be a list.', $collection ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Collection names are fixed and diagnostics are escaped at presentation boundaries.
			}
			foreach ( $records as $record ) {
				if ( ! is_array( $record ) || array_is_list( $record ) ) {
					throw new \InvalidArgumentException( 'Each portable entity must be a JSON object.' );
				}
				$allowed = 'categories' === $collection
					? array( 'id', 'name', 'slug', 'description', 'parentId' )
					: array( 'id', 'name', 'slug', 'description' );
				$this->assert_keys( $record, $allowed, 'entity' );
				foreach ( array( 'id', 'name', 'slug' ) as $required ) {
					if ( ! isset( $record[ $required ] ) || ! is_string( $record[ $required ] ) || '' === trim( $record[ $required ] ) ) {
						throw new \InvalidArgumentException( sprintf( 'Entity field "%s" must be a non-empty string.', $required ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Field name is an internal allowlisted value.
					}
				}
				if ( ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $record['id'] ) ) {
					throw new \InvalidArgumentException( 'Portable entity IDs must be UUID version 4 values.' );
				}
				if ( str_contains( $record['slug'], '/' ) || str_contains( $record['slug'], '\\' ) || preg_match( '/[\x00-\x1F\x7F]/', $record['slug'] ) ) {
					throw new \InvalidArgumentException( 'Portable entity slugs must be one safe route segment.' );
				}
				if ( isset( $record['description'] ) && ! is_string( $record['description'] ) ) {
					throw new \InvalidArgumentException( 'Entity descriptions must be strings.' );
				}
				if ( isset( $ids[ $record['id'] ] ) || isset( $slugs[ $collection ][ $record['slug'] ] ) ) {
					throw new \InvalidArgumentException( 'Portable entity IDs and collection slugs must be unique.' );
				}
				$ids[ $record['id'] ]                    = $collection;
				$slugs[ $collection ][ $record['slug'] ] = true;
				$normalized_record                       = array(
					'id'   => $record['id'],
					'name' => $record['name'],
					'slug' => $record['slug'],
				);
				if ( isset( $record['description'] ) ) {
					$normalized_record['description'] = $record['description'];
				}
				if ( isset( $record['parentId'] ) ) {
					$normalized_record['parentId'] = $record['parentId'];
				}
				$normalized[ $collection ][] = $normalized_record;
			}
			usort(
				$normalized[ $collection ],
				static fn( array $left, array $right ): int => strcmp( $left['slug'], $right['slug'] )
			);
		}

		$this->validate_category_hierarchy( $normalized['categories'] );
		if ( array() === $normalized['categories'] && array() === $normalized['tags'] ) {
			throw new \InvalidArgumentException( 'entities.json must contain at least one supported entity.' );
		}

		return $normalized;
	}

	/**
	 * Serializes a validated entity document deterministically.
	 *
	 * @param array<string, mixed> $entities Entity records.
	 * @return string Pretty-printed UTF-8 JSON.
	 * @throws \InvalidArgumentException When entity records are invalid.
	 */
	public function serialize( array $entities ): string {
		$validated = $this->validate( $entities );
		try {
			$encoded = json_encode( $validated, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Use native JSON serialization so source parsing tests run without bootstrapping WordPress.
		} catch ( \JsonException $exception ) {
			throw new \InvalidArgumentException( 'Portable entities could not be encoded as JSON.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve JSON encoding details internally; source diagnostics escape messages at presentation boundaries.
		}
		return $encoded;
	}

	/**
	 * Ensures category parent references exist and cannot form a cycle.
	 *
	 * @param list<array<string, mixed>> $categories Category records.
	 * @throws \InvalidArgumentException When hierarchy references are invalid.
	 */
	private function validate_category_hierarchy( array $categories ): void {
		$parents = array();
		foreach ( $categories as $category ) {
			$parents[ $category['id'] ] = $category['parentId'] ?? null;
		}
		foreach ( $parents as $id => $parent_id ) {
			if ( null !== $parent_id && ( ! is_string( $parent_id ) || ! array_key_exists( $parent_id, $parents ) ) ) {
				throw new \InvalidArgumentException( 'A category parentId must reference another category in this source.' );
			}
			$visited = array( $id => true );
			while ( null !== $parent_id ) {
				if ( isset( $visited[ $parent_id ] ) ) {
					throw new \InvalidArgumentException( 'The portable category hierarchy cannot contain cycles.' );
				}
				$visited[ $parent_id ] = true;
				$parent_id             = $parents[ $parent_id ];
			}
		}
	}

	/**
	 * Rejects fields this source format version cannot preserve.
	 *
	 * @param array<string, mixed> $value Candidate JSON object.
	 * @param string[]             $allowed Supported keys.
	 * @param string               $name Object name in diagnostics.
	 * @throws \InvalidArgumentException When an unknown key is present.
	 */
	private function assert_keys( array $value, array $allowed, string $name ): void {
		$unknown = array_diff( array_keys( $value ), $allowed );
		if ( array() !== $unknown ) {
			throw new \InvalidArgumentException( sprintf( '%s contains unsupported key "%s".', $name, (string) reset( $unknown ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Field/key names are internal schema diagnostics and presentation escapes output.
		}
	}
}
