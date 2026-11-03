<?php
/**
 * Parses and serializes portable Gutenberg post and page documents.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Defines the portable frontmatter contract while preserving the Gutenberg body verbatim.
 */
final class PortableContentDocument {
	/**
	 * Supported frontmatter fields for the initial content format.
	 *
	 * @var string[]
	 */
	private const FIELDS = array(
		'id',
		'title',
		'date',
		'modified',
		'excerpt',
		'parentId',
		'template',
		'authorIds',
		'termIds',
		'featuredMediaId',
		'menuOrder',
	);

	/**
	 * Parses a YAML-frontmatter document into metadata and its untouched block-markup body.
	 *
	 * @param string $document Complete portable post/page document.
	 * @param string $slug     Slug derived from the content document's filename.
	 * @return array{metadata: array<string, mixed>, content: string} Parsed fields and Gutenberg body.
	 * @throws \InvalidArgumentException When frontmatter or required metadata is invalid.
	 */
	public function parse( string $document, string $slug ): array {
		// Delimit frontmatter with standalone YAML markers while leaving the body unchanged.
		if ( ! preg_match( '/\A---\R(.*?)\R---(?:\R|\z)(.*)\z/s', $document, $matches ) ) {
			throw new \InvalidArgumentException( 'A portable content document must start with a YAML frontmatter block.' );
		}

		try {
			$metadata = Yaml::parse( $matches[1], Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE );
		} catch ( ParseException $exception ) {
			throw new \InvalidArgumentException( 'Portable content frontmatter is not valid YAML.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the YAML cause internally; content diagnostics escape messages at presentation boundaries.
		}
		if ( ! is_array( $metadata ) || array_is_list( $metadata ) ) {
			throw new \InvalidArgumentException( 'Portable content frontmatter must be a YAML mapping.' );
		}

		// Keep the path-derived slug as the single source of truth for portable content identity.
		$this->assert_keys( $metadata );
		$this->assert_slug( $slug );
		$metadata['slug']   = $slug;
		$metadata['status'] = 'published';
		$this->validate_metadata( $metadata, true );

		return array(
			'metadata' => $metadata,
			'content'  => $matches[2],
		);
	}

	/**
	 * Serializes validated metadata and block markup as a version-1 source document.
	 *
	 * @param array<string, mixed> $metadata Portable content frontmatter.
	 * @param string               $content  Native Gutenberg markup or empty content.
	 * @return string Complete YAML-frontmatter document.
	 * @throws \InvalidArgumentException When metadata is invalid.
	 */
	public function serialize( array $metadata, string $content ): string {
		$this->validate_metadata( $metadata, true );
		unset( $metadata['slug'], $metadata['status'] );

		return "---\n" . Yaml::dump( $metadata, 2, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK ) . "---\n" . $content;
	}

	/**
	 * Validates the shared metadata contract for published posts and pages.
	 *
	 * @param array<string, mixed> $metadata Decoded YAML mapping.
	 * @param bool                 $has_path_slug Whether the internal metadata includes its filename-derived slug.
	 * @throws \InvalidArgumentException When required fields, types, or values are unsupported.
	 */
	private function validate_metadata( array $metadata, bool $has_path_slug = false ): void {
		$this->assert_keys( $metadata, $has_path_slug );
		$required_fields = array( 'id', 'title', 'date' );
		if ( $has_path_slug ) {
			$required_fields[] = 'slug';
			$required_fields[] = 'status';
		}
		foreach ( $required_fields as $required ) {
			if ( ! isset( $metadata[ $required ] ) || ! is_string( $metadata[ $required ] ) || '' === trim( $metadata[ $required ] ) ) {
				throw new \InvalidArgumentException( sprintf( 'Content field "%s" must be a non-empty string.', $required ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Field names are fixed by the source contract; diagnostic presentation escapes displayed text.
			}
		}

		$this->assert_uuid( $metadata['id'], 'id' );
		if ( $has_path_slug && 'published' !== $metadata['status'] ) {
			throw new \InvalidArgumentException( 'Portable content status must be "published"; private statuses are not included.' );
		}
		if ( $has_path_slug ) {
			$this->assert_slug( $metadata['slug'] );
		}
		$this->assert_timestamp( $metadata['date'], 'date' );

		foreach ( array(
			'modified'        => 'modified',
			'parentId'        => 'parentId',
			'featuredMediaId' => 'featuredMediaId',
		) as $field => $type ) {
			if ( ! isset( $metadata[ $field ] ) ) {
				continue;
			}
			if ( 'modified' === $type ) {
				$this->assert_timestamp( $metadata[ $field ], $field );
			} else {
				$this->assert_uuid( $metadata[ $field ], $field );
			}
		}

		foreach ( array( 'excerpt', 'template' ) as $field ) {
			if ( isset( $metadata[ $field ] ) && ! is_string( $metadata[ $field ] ) ) {
				throw new \InvalidArgumentException( sprintf( 'Content field "%s" must be a string.', $field ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Field names are fixed by the source contract; diagnostic presentation escapes displayed text.
			}
		}

		foreach ( array( 'authorIds', 'termIds' ) as $field ) {
			if ( ! isset( $metadata[ $field ] ) ) {
				continue;
			}
			if ( ! is_array( $metadata[ $field ] ) || ! array_is_list( $metadata[ $field ] ) ) {
				throw new \InvalidArgumentException( sprintf( 'Content field "%s" must be a list of portable IDs.', $field ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Field names are fixed by the source contract; diagnostic presentation escapes displayed text.
			}
			foreach ( $metadata[ $field ] as $portable_id ) {
				$this->assert_uuid( $portable_id, $field );
			}
		}

		if ( isset( $metadata['menuOrder'] ) && ! is_int( $metadata['menuOrder'] ) ) {
			throw new \InvalidArgumentException( 'Content field "menuOrder" must be an integer.' );
		}
	}

	/**
	 * Rejects frontmatter fields that this version cannot preserve.
	 *
	 * @param array<string, mixed> $metadata Frontmatter mapping.
	 * @param bool                 $has_path_slug Whether the internal metadata includes its filename-derived slug.
	 * @throws \InvalidArgumentException When an unknown key is present.
	 */
	private function assert_keys( array $metadata, bool $has_path_slug = false ): void {
		$allowed_fields = self::FIELDS;
		if ( $has_path_slug ) {
			$allowed_fields[] = 'slug';
			$allowed_fields[] = 'status';
		}
		$unknown = array_diff( array_keys( $metadata ), $allowed_fields );
		if ( array() !== $unknown ) {
			throw new \InvalidArgumentException( sprintf( 'Content frontmatter contains unsupported field "%s".', (string) reset( $unknown ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Unknown source fields are retained only in plain-text diagnostics and escaped by the presentation layer.
		}
	}

	/**
	 * Ensures a timestamp uses a valid RFC 3339 date and timezone.
	 *
	 * @param mixed  $value Timestamp candidate.
	 * @param string $field Field name for diagnostics.
	 * @throws \InvalidArgumentException When the timestamp is malformed or impossible.
	 */
	private function assert_timestamp( mixed $value, string $field ): void {
		// Require RFC 3339 time and timezone syntax before validating the calendar date.
		if (
			! is_string( $value ) ||
			! preg_match( '/^(\d{4})-(\d{2})-(\d{2})T([01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d+)?(?:Z|[+-](?:0\d|1[0-3]):[0-5]\d|\+14:00|-14:00)$/', $value, $parts ) ||
			! checkdate( (int) ( $parts[2] ?? 0 ), (int) ( $parts[3] ?? 0 ), (int) ( $parts[1] ?? 0 ) )
		) {
			throw new \InvalidArgumentException( sprintf( 'Content field "%s" must be a valid RFC 3339 timestamp.', $field ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Field names are fixed by the source contract; diagnostic presentation escapes displayed text.
		}
	}

	/**
	 * Validates a portable UUID v4 reference.
	 *
	 * @param mixed  $value UUID candidate.
	 * @param string $field Field name for diagnostics.
	 * @throws \InvalidArgumentException When the value is not a UUID v4 string.
	 */
	private function assert_uuid( mixed $value, string $field ): void {
		// Portable metadata references must be canonical UUID version 4 values.
		if ( ! is_string( $value ) || ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value ) ) {
			throw new \InvalidArgumentException( sprintf( 'Content field "%s" must be a portable UUID v4.', $field ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Field names are fixed by the source contract; diagnostic presentation escapes displayed text.
		}
	}

	/**
	 * Validates a route slug that does not escape its content directory.
	 *
	 * @param string $slug Portable path slug.
	 * @throws \InvalidArgumentException When the slug contains path separators or unsafe components.
	 */
	private function assert_slug( string $slug ): void {
		// Control characters are rejected along with separators and dot path segments.
		if ( str_contains( $slug, '/' ) || str_contains( $slug, '\\' ) || in_array( $slug, array( '.', '..' ), true ) || preg_match( '/[\x00-\x1F\x7F]/', $slug ) ) {
			throw new \InvalidArgumentException( 'Content slug must be a single safe route segment.' );
		}
	}
}
