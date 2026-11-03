<?php
/**
 * Validates and serializes shared portable source records.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

/**
 * Defines the initial shared category/tag entity document contract.
 */
final class PortableEntityDocument {
	/**
	 * Validates version-one shared categories and tags.
	 *
	 * @param array<string, mixed> $entities Decoded entities document.
	 * @param bool                 $allow_media Whether legacy/internal media records are accepted.
	 * @return array{formatVersion: int, categories: list<array<string, mixed>>, tags: list<array<string, mixed>>, media: list<array<string, mixed>>} Normalized entity data.
	 * @throws \InvalidArgumentException When fields, IDs, references, or slugs are invalid.
	 */
	public function validate( array $entities, bool $allow_media = true ): array {
		$allowed_keys = array( 'formatVersion', 'categories', 'tags' );
		if ( $allow_media ) {
			$allowed_keys[] = 'media';
		}
		$this->assert_keys( $entities, $allowed_keys, 'taxonomies.json' );
		if ( 1 !== ( $entities['formatVersion'] ?? null ) ) {
			throw new \InvalidArgumentException( 'taxonomies.json must declare formatVersion 1.' );
		}

		$normalized = array(
			'formatVersion' => 1,
			'categories'    => array(),
			'tags'          => array(),
			'media'         => array(),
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
				// Entity IDs use the portable UUID v4 format.
				if ( ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $record['id'] ) ) {
					throw new \InvalidArgumentException( 'Portable entity IDs must be UUID version 4 values.' );
				}
				// Slugs are one route segment and cannot contain separators or control bytes.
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

		$media = $allow_media ? ( $entities['media'] ?? array() ) : array();
		if ( ! is_array( $media ) || ! array_is_list( $media ) ) {
			throw new \InvalidArgumentException( 'The media entity collection must be a list.' );
		}
		$media_paths = array();
		foreach ( $media as $record ) {
			if ( ! is_array( $record ) || array_is_list( $record ) ) {
				throw new \InvalidArgumentException( 'Each portable media entity must be a JSON object.' );
			}
			$this->assert_keys( $record, array( 'id', 'path', 'altText', 'caption', 'description' ), 'media entity' );
			foreach ( array( 'id', 'path' ) as $required ) {
				if ( ! isset( $record[ $required ] ) || ! is_string( $record[ $required ] ) || '' === trim( $record[ $required ] ) ) {
					throw new \InvalidArgumentException( sprintf( 'Media field "%s" must be a non-empty string.', $required ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Field name is fixed by the media schema.
				}
			}
			// Media IDs share the portable UUID v4 contract used by categories and tags.
			if ( ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $record['id'] ) ) {
				throw new \InvalidArgumentException( 'Portable media IDs must be UUID version 4 values.' );
			}
			$this->assert_public_path( $record['path'] );
			$path_key = $this->normalized_path_key( $record['path'] );
			if ( isset( $ids[ $record['id'] ] ) || isset( $media_paths[ $path_key ] ) ) {
				throw new \InvalidArgumentException( 'Portable entity IDs and media paths must be unique.' );
			}
			$ids[ $record['id'] ]     = 'media';
			$media_paths[ $path_key ] = true;
			$normalized_record        = array(
				'id'   => $record['id'],
				'path' => $record['path'],
			);
			foreach ( array( 'altText', 'caption', 'description' ) as $field ) {
				if ( isset( $record[ $field ] ) ) {
					if ( ! is_string( $record[ $field ] ) ) {
						throw new \InvalidArgumentException( sprintf( 'Media field "%s" must be a string.', $field ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Field name is fixed by the media schema.
					}
					$normalized_record[ $field ] = $record[ $field ];
				}
			}
			$normalized['media'][] = $normalized_record;
		}
		usort( $normalized['media'], static fn( array $left, array $right ): int => strcmp( $left['path'], $right['path'] ) );

		$this->validate_category_hierarchy( $normalized['categories'] );
		if ( array() === $normalized['categories'] && array() === $normalized['tags'] && array() === $normalized['media'] ) {
			throw new \InvalidArgumentException( 'taxonomies.json must contain at least one supported entity.' );
		}

		return $normalized;
	}

	/**
	 * Ensures media paths remain beneath the source public directory.
	 *
	 * @param string $path Relative path beneath public/.
	 * @throws \InvalidArgumentException When path components are unsafe.
	 */
	private function assert_public_path( string $path ): void {
		// Public paths must be valid UTF-8 and exclude filesystem-reserved characters.
		if ( str_starts_with( $path, '/' ) || 1 !== preg_match( '//u', $path ) || preg_match( '#[\\\\:*?"<>|\x00-\x1F\x7F]#u', $path ) ) {
			throw new \InvalidArgumentException( 'Portable media paths must be safe relative paths beneath public/.' );
		}
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				throw new \InvalidArgumentException( 'Portable media paths cannot contain empty or traversal segments.' );
			}
		}
	}

	/**
	 * Builds a Unicode-aware collision key while leaving the serialized source path unchanged.
	 *
	 * @param string $path Portable public-relative path.
	 * @return string Normalized path key.
	 * @throws \InvalidArgumentException When Unicode path normalization is unavailable.
	 */
	private function normalized_path_key( string $path ): string {
		if ( preg_match( '/[^\x00-\x7F]/', $path ) && ( ! class_exists( '\\Normalizer' ) || ! function_exists( 'mb_strtolower' ) ) ) {
			throw new \InvalidArgumentException( 'Unicode media paths require the intl and mbstring extensions to detect portable path collisions safely.' );
		}
		if ( class_exists( '\\Normalizer' ) ) {
			$normalized = \Normalizer::normalize( $path, \Normalizer::FORM_C );
			if ( is_string( $normalized ) ) {
				$path = $normalized;
			}
		}
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $path, 'UTF-8' ) : strtolower( $path );
	}

	/**
	 * Serializes a validated entity document deterministically.
	 *
	 * @param array<string, mixed> $entities Entity records.
	 * @return string Pretty-printed UTF-8 JSON.
	 * @throws \InvalidArgumentException When entity records are invalid.
	 */
	public function serialize( array $entities ): string {
		$validated  = $this->validate( $entities );
		$serialized = array( 'formatVersion' => 1 );
		foreach ( array( 'categories', 'tags' ) as $collection ) {
			if ( array() !== $validated[ $collection ] ) {
				$serialized[ $collection ] = $validated[ $collection ];
			}
		}
		try {
			$encoded = json_encode( $serialized, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Use native JSON serialization so source parsing tests run without bootstrapping WordPress.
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
