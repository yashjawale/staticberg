<?php
/**
 * The `.staticberg/navigation.json` source file.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Parses and serializes navigation menus.
 *
 * A menu is `array{slug: string, title: string, content: string}`, where `content` is exact block
 * markup of its links, with pages and other entities referenced portably (see {@see EntityReferences}).
 */
final class NavigationDocument {
	/**
	 * Source path of the file.
	 *
	 * @var string
	 */
	public const PATH = '.staticberg/navigation.json';

	/**
	 * Parses and validates the file.
	 *
	 * @param string $json File contents.
	 * @return array<int, array<string, string>> Menus in file order.
	 * @throws SourceException With code `invalid_file` when a menu is malformed or its slug repeats.
	 */
	public static function parse( string $json ): array {
		$data = SourceJson::decode( $json, self::PATH );
		SourceFields::assert_keys( $data, array( 'menus' ), self::PATH );

		$menus = array();
		foreach ( SourceFields::entries( $data, 'menus', self::PATH ) as $entry ) {
			SourceFields::assert_keys( $entry, array( 'slug', 'title', 'content' ), self::PATH );
			$slug = SourceFields::slug( $entry, self::PATH );
			SourceFields::assert_unique( $menus, $slug, self::PATH );
			$menus[ $slug ] = array(
				'slug'    => $slug,
				'title'   => SourceFields::string( $entry, 'title', self::PATH ),
				'content' => SourceFields::string( $entry, 'content', self::PATH ),
			);
		}

		return array_values( $menus );
	}

	/**
	 * Serializes menus sorted by slug.
	 *
	 * @param array<int, array<string, string>> $menus Menus.
	 * @return string File contents, or an empty string when there are no menus and the file should not exist.
	 */
	public static function serialize( array $menus ): string {
		if ( array() === $menus ) {
			return '';
		}
		usort( $menus, static fn( array $a, array $b ): int => strcmp( $a['slug'], $b['slug'] ) );

		return SourceJson::encode( array( 'menus' => array_map( static fn( array $menu ): array => array_filter( $menu, static fn( string $value ): bool => '' !== $value ), $menus ) ) );
	}
}
