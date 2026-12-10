<?php
/**
 * The `.staticberg/templates.json` source file and the template files beside it.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Parses and serializes the details of customized templates and template parts.
 *
 * The markup of a template lives in `.staticberg/templates/<slug>.html` and of a part in
 * `.staticberg/parts/<slug>.html`. This file adds what markup cannot carry:
 *
 * - A template is `array{slug: string, title: string, description: string, suggestion: bool}`. `suggestion` marks a template WordPress offered as a suggestion rather than a custom one the page editor lists.
 * - A part is `array{slug: string, title: string, description: string, area: string}`.
 *
 * A template or part file without an entry takes its slug as title, and a part is then uncategorized.
 */
final class TemplatesDocument {
	/**
	 * Source path of the file.
	 *
	 * @var string
	 */
	public const PATH = '.staticberg/templates.json';

	/**
	 * Kind name of templates, also used in diagnostics and as the source directory's name.
	 *
	 * @var string
	 */
	public const TEMPLATE = 'templates';

	/**
	 * Kind name of template parts.
	 *
	 * @var string
	 */
	public const PART = 'parts';

	/**
	 * Area of a part that has none.
	 *
	 * @var string
	 */
	public const UNCATEGORIZED = 'uncategorized';

	/**
	 * Gets the source path of a template or part file.
	 *
	 * @param string $kind {@see self::TEMPLATE} or {@see self::PART}.
	 * @param string $slug Template slug.
	 * @return string Path such as `.staticberg/templates/single.html`.
	 */
	public static function file_path( string $kind, string $slug ): string {
		return '.staticberg/' . $kind . '/' . $slug . '.html';
	}

	/**
	 * Parses and validates the file.
	 *
	 * @param string $json File contents.
	 * @return array{templates: array<string, array<string, mixed>>, parts: array<string, array<string, string>>} Entries by slug.
	 * @throws SourceException With code `invalid_file` when an entry is malformed or its slug repeats.
	 */
	public static function parse( string $json ): array {
		$data = SourceJson::decode( $json, self::PATH );
		SourceFields::assert_keys( $data, array( self::TEMPLATE, self::PART ), self::PATH );

		$templates = array();
		foreach ( SourceFields::entries( $data, self::TEMPLATE, self::PATH ) as $entry ) {
			SourceFields::assert_keys( $entry, array( 'slug', 'title', 'description', 'suggestion' ), self::PATH );
			$slug = self::file_slug( $entry );
			SourceFields::assert_unique( $templates, $slug, self::PATH );
			$templates[ $slug ] = array(
				'title'       => SourceFields::string( $entry, 'title', self::PATH ),
				'description' => SourceFields::string( $entry, 'description', self::PATH ),
				'suggestion'  => SourceFields::bool( $entry, 'suggestion', self::PATH ),
			);
		}

		$parts = array();
		foreach ( SourceFields::entries( $data, self::PART, self::PATH ) as $entry ) {
			SourceFields::assert_keys( $entry, array( 'slug', 'title', 'description', 'area' ), self::PATH );
			$slug = self::file_slug( $entry );
			SourceFields::assert_unique( $parts, $slug, self::PATH );
			$area = SourceFields::string( $entry, 'area', self::PATH );
			// An area is a slug such as "header"; this also keeps odd text from becoming a new taxonomy term.
			if ( '' !== $area && ! self::is_file_slug( $area ) ) {
				throw SourceException::create( 'invalid_file', __( 'The "area" must be a slug such as "header" or "footer".', 'staticberg' ), self::PATH );
			}
			$parts[ $slug ] = array(
				'title'       => SourceFields::string( $entry, 'title', self::PATH ),
				'description' => SourceFields::string( $entry, 'description', self::PATH ),
				'area'        => $area,
			);
		}

		return array(
			self::TEMPLATE => $templates,
			self::PART     => $parts,
		);
	}

	/**
	 * Serializes entries sorted by slug, omitting empty optional fields.
	 *
	 * @param array<string, array<string, mixed>>  $templates Template details by slug.
	 * @param array<string, array<string, string>> $parts     Part details by slug.
	 * @return string File contents, or an empty string when there is nothing to record and the file should not exist.
	 */
	public static function serialize( array $templates, array $parts ): string {
		$data = array();
		foreach ( array(
			self::TEMPLATE => $templates,
			self::PART     => $parts,
		) as $kind => $entries ) {
			ksort( $entries, SORT_STRING );
			$list = array();
			foreach ( $entries as $slug => $details ) {
				$list[] = array_filter( array( 'slug' => (string) $slug ) + $details, static fn( mixed $value ): bool => '' !== $value && false !== $value );
			}
			$data[ $kind ] = $list;
		}

		$data = array_filter( $data );

		return array() === $data ? '' : SourceJson::encode( $data );
	}

	/**
	 * Reads and validates the slug of an entry, which becomes a file name.
	 *
	 * @param array<string, mixed> $entry Decoded entry.
	 * @return string Slug.
	 * @throws SourceException With code `invalid_file` when it is not a safe file name.
	 */
	private static function file_slug( array $entry ): string {
		$slug = SourceFields::slug( $entry, self::PATH );
		if ( ! self::is_file_slug( $slug ) ) {
			throw SourceException::create(
				'invalid_file',
				sprintf(
					/* translators: %s: template slug. */
					__( 'The slug "%s" must use only lowercase letters, numbers, hyphens, and underscores.', 'staticberg' ),
					$slug
				),
				self::PATH
			);
		}

		return $slug;
	}

	/**
	 * Tells whether a template slug can be a file name and is one WordPress keeps unchanged.
	 *
	 * @param string $slug Template slug.
	 * @return bool Whether it is lowercase letters, numbers, hyphens, and underscores, starting with a letter or number.
	 */
	public static function is_file_slug( string $slug ): bool {
		return 1 === preg_match( '/^[a-z0-9][a-z0-9_-]*$/', $slug ) && strlen( $slug ) <= 150;
	}
}
