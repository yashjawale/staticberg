<?php
/**
 * Validates and serializes portable synced and unsynced patterns.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

/**
 * Defines stable pattern metadata and content for source round-trips.
 */
final class PortablePatternDocument {
	/**
	 * Validates a patterns.json document and every cross-pattern reference.
	 *
	 * @param array<string, mixed> $document Decoded pattern document.
	 * @return array{formatVersion: int, patterns: list<array<string, mixed>>} Normalized patterns.
	 * @throws \InvalidArgumentException When pattern fields, IDs, slugs, or references are invalid.
	 */
	public function validate( array $document ): array {
		if ( array_diff( array_keys( $document ), array( 'formatVersion', 'patterns' ) ) || 1 !== ( $document['formatVersion'] ?? null ) ) {
			throw new \InvalidArgumentException( '.staticberg/patterns.json must contain only formatVersion 1 and patterns.' );
		}
		$patterns = $document['patterns'] ?? null;
		if ( ! is_array( $patterns ) || ! array_is_list( $patterns ) || array() === $patterns ) {
			throw new \InvalidArgumentException( 'Portable patterns must be a non-empty list.' );
		}
		$ids   = array();
		$slugs = array();
		$items = array();
		foreach ( $patterns as $pattern ) {
			if ( ! is_array( $pattern ) || array_is_list( $pattern ) || array_diff( array_keys( $pattern ), array( 'id', 'slug', 'title', 'description', 'syncStatus', 'content', 'categories' ) ) ) {
				throw new \InvalidArgumentException( 'Each portable pattern must be an object with supported fields.' );
			}
			foreach ( array( 'id', 'slug', 'title', 'syncStatus', 'content' ) as $field ) {
				if ( ! isset( $pattern[ $field ] ) || ! is_string( $pattern[ $field ] ) ) {
					throw new \InvalidArgumentException( sprintf( 'Portable pattern field "%s" must be a string.', $field ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Field name comes from a fixed schema allowlist.
				}
			}
			// Pattern IDs use portable UUID v4 values; slug checks reject unsafe path/control characters.
			if ( ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $pattern['id'] ) || '' === trim( $pattern['title'] ) || '' === $pattern['slug'] || str_contains( $pattern['slug'], '/' ) || str_contains( $pattern['slug'], '\\' ) || preg_match( '/[\x00-\x1F\x7F]/', $pattern['slug'] ) ) {
				throw new \InvalidArgumentException( 'Portable pattern IDs, titles, and slugs must be valid and non-empty.' );
			}
			if ( ! in_array( $pattern['syncStatus'], array( 'synced', 'unsynced', 'partial' ), true ) ) {
				throw new \InvalidArgumentException( 'Portable pattern syncStatus must be synced, unsynced, or partial.' );
			}
			if ( isset( $ids[ $pattern['id'] ] ) || isset( $slugs[ $pattern['slug'] ] ) ) {
				throw new \InvalidArgumentException( 'Portable pattern IDs and slugs must be unique.' );
			}
			$categories                = $this->validate_categories( $pattern['categories'] ?? array() );
			$ids[ $pattern['id'] ]     = true;
			$slugs[ $pattern['slug'] ] = true;
			$items[]                   = array(
				'id'         => $pattern['id'],
				'slug'       => $pattern['slug'],
				'title'      => $pattern['title'],
				'syncStatus' => $pattern['syncStatus'],
				'content'    => $pattern['content'],
			);
			if ( isset( $pattern['description'] ) ) {
				if ( ! is_string( $pattern['description'] ) ) {
					throw new \InvalidArgumentException( 'Portable pattern description must be a string.' );
				}
				if ( '' !== $pattern['description'] ) {
					$items[ count( $items ) - 1 ]['description'] = $pattern['description'];
				}
			}
			if ( array() !== $categories ) {
				$items[ count( $items ) - 1 ]['categories'] = $categories;
			}
		}
		foreach ( $items as $pattern ) {
			// Collect portable pattern tokens to reject dangling references and direct self-references.
			preg_match_all( '/staticberg-pattern:\/\/([0-9a-f-]{36})/i', $pattern['content'], $matches );
			foreach ( $matches[1] as $reference ) {
				if ( ! isset( $ids[ $reference ] ) ) {
					throw new \InvalidArgumentException( 'A portable pattern references a pattern ID missing from patterns.json.' );
				}
				if ( $reference === $pattern['id'] ) {
					throw new \InvalidArgumentException( 'A portable pattern cannot directly reference itself.' );
				}
			}
		}
		usort( $items, static fn( array $left, array $right ): int => strcmp( $left['slug'], $right['slug'] ) );
		return array(
			'formatVersion' => 1,
			'patterns'      => $items,
		);
	}

	/**
	 * Validates and sorts portable pattern categories.
	 *
	 * @param mixed $categories Candidate category list.
	 * @return list<array{slug: string, name: string}> Normalized category records.
	 * @throws \InvalidArgumentException When category metadata is malformed or duplicated.
	 */
	private function validate_categories( mixed $categories ): array {
		if ( ! is_array( $categories ) || ! array_is_list( $categories ) ) {
			throw new \InvalidArgumentException( 'Portable pattern categories must be a list.' );
		}
		$normalized = array();
		$seen       = array();
		foreach ( $categories as $category ) {
			if ( ! is_array( $category ) || array_is_list( $category ) || array_diff( array_keys( $category ), array( 'slug', 'name' ) ) || ! isset( $category['slug'], $category['name'] ) || ! is_string( $category['slug'] ) || ! is_string( $category['name'] ) ) {
				throw new \InvalidArgumentException( 'Each pattern category must contain a string slug and name.' );
			}
			// Category slugs cannot contain control bytes or path separators.
			if ( '' === $category['slug'] || '' === trim( $category['name'] ) || str_contains( $category['slug'], '/' ) || str_contains( $category['slug'], '\\' ) || preg_match( '/[\x00-\x1F\x7F]/', $category['slug'] ) || isset( $seen[ $category['slug'] ] ) ) {
				throw new \InvalidArgumentException( 'Pattern category names and unique slugs must be valid and non-empty.' );
			}
			$seen[ $category['slug'] ] = true;
			$normalized[]              = array(
				'slug' => $category['slug'],
				'name' => $category['name'],
			);
		}
		usort( $normalized, static fn( array $left, array $right ): int => strcmp( $left['slug'], $right['slug'] ) );
		return $normalized;
	}

	/**
	 * Encodes a validated document deterministically.
	 *
	 * @param array<string, mixed> $document Pattern data.
	 * @return string Pretty-printed JSON.
	 * @throws \InvalidArgumentException When validation or JSON encoding fails.
	 */
	public function serialize( array $document ): string {
		try {
			return json_encode( $this->validate( $document ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Portable source serialization is tested without WordPress bootstrap.
		} catch ( \JsonException $exception ) {
			throw new \InvalidArgumentException( 'Portable patterns could not be encoded as JSON.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the JSON failure for internal diagnostics.
		}
	}
}
