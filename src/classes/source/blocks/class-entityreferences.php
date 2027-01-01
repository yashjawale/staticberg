<?php
/**
 * Converts references to other site entities in block markup between WordPress and portable source.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Replaces database IDs that point at patterns, navigation menus, pages, posts, custom post type items, and terms with `kind:key` references, and back.
 *
 * A portable reference names the entity by how source identifies it, never by ID:
 *
 * - `pattern:<slug>` and `navigation:<slug>`: a `wp_block` or `wp_navigation` record, by slug.
 * - `page:<path>` and `post:<slug>`: published content, by its source path.
 * - `category:<slug>` and `tag:<slug>`: a term, by slug.
 * - `type.<post type>:<path>` and `term.<taxonomy>:<slug>`: a custom post type item or a custom taxonomy term.
 *
 * Only these block attributes are known to hold such an ID:
 *
 * - `core/block` `ref` (a pattern) and `core/navigation` `ref`.
 * - `core/page-list` `parentPageID`.
 * - `id` of `core/navigation-link` and `core/navigation-submenu`, whose `kind` and `type` attributes say what it points at.
 * - Each `id` in `core/latest-posts` `categories`.
 * - In `core/query` `query`: the items of `exclude` and `parents` (of the queried post type), the legacy
 *   `categoryIds` and `tagIds`, and the term lists of `taxQuery`, both `{"category":[…]}` and the newer
 *   `{"include":{"category":[…]},"exclude":{"post_tag":[…]}}`.
 * - In `core/terms-query` `termQuery`: the items of `include`, terms of its `taxonomy`.
 *
 * Edits never reformat the block: only the attribute that holds a converted ID is re-encoded, the way WordPress
 * encodes it (see {@see BlockAttributes}); everything else is left as written.
 */
final class EntityReferences {
	/**
	 * Kinds of built-in entity a reference can name.
	 *
	 * @var string[]
	 */
	public const KINDS = array( 'pattern', 'navigation', 'page', 'post', 'category', 'tag' );

	/**
	 * Start of the kind that names a custom post type item, followed by the post type.
	 *
	 * @var string
	 */
	public const TYPE_PREFIX = 'type.';

	/**
	 * Start of the kind that names a custom taxonomy term, followed by the taxonomy.
	 *
	 * @var string
	 */
	public const TERM_PREFIX = 'term.';

	/**
	 * Finds database IDs that point at entities source can reference.
	 *
	 * @param string $content Block markup.
	 * @return array<int, array{kind: string, id: int}> Unique kind and ID pairs in document order.
	 */
	public static function find_ids( string $content ): array {
		$found = array();
		foreach ( BlockComments::find( $content ) as $block ) {
			foreach ( self::locations( $block['name'], $block['attributes'] ) as $location ) {
				$id = self::as_id( $location['value'] );
				if ( null !== $location['kind'] && null !== $id ) {
					$found[ $location['kind'] . ':' . $id ] = array(
						'kind' => $location['kind'],
						'id'   => $id,
					);
				}
			}
		}

		return array_values( $found );
	}

	/**
	 * Finds references written in portable form.
	 *
	 * @param string $content Portable block markup.
	 * @return string[] Unique references such as `page:docs/install`, each of which must name an entity in source.
	 */
	public static function find_portable( string $content ): array {
		$found = array();
		foreach ( BlockComments::find( $content ) as $block ) {
			foreach ( self::locations( $block['name'], $block['attributes'] ) as $location ) {
				if ( is_string( $location['value'] ) && self::is_reference( $location['value'] ) ) {
					$found[ $location['value'] ] = $location['value'];
				}
			}
		}

		return array_values( $found );
	}

	/**
	 * Lists references to entities that source cannot name, such as a menu link that does not say what it points at.
	 *
	 * @param string $content Block markup.
	 * @return array<int, array{block: string, key: string}> Block name and attribute (dot-separated when nested, without list indexes), in document order.
	 */
	public static function find_unsupported( string $content ): array {
		$found = array();
		foreach ( BlockComments::find( $content ) as $block ) {
			foreach ( self::locations( $block['name'], $block['attributes'] ) as $location ) {
				// A reference is already portable, so only a database ID can be unsupported.
				if ( null === $location['kind'] && null !== self::as_id( $location['value'] ) ) {
					$key                                  = implode( '.', array_filter( $location['path'], 'is_string' ) );
					$found[ $block['name'] . '.' . $key ] = array(
						'block' => $block['name'],
						'key'   => $key,
					);
				}
			}
		}

		return array_values( $found );
	}

	/**
	 * Words a kind for a message: the post type or taxonomy of a custom one, otherwise the kind itself.
	 *
	 * @param string $kind Kind of a reference.
	 * @return string Such as `page`, `book`, or `genre`.
	 */
	public static function name_of( string $kind ): string {
		return str_contains( $kind, '.' ) ? substr( $kind, strpos( $kind, '.' ) + 1 ) : $kind;
	}

	/**
	 * Replaces database IDs with portable references.
	 *
	 * IDs missing from the maps are left unchanged, so callers check {@see self::find_ids()} first.
	 *
	 * @param string                           $content Block markup.
	 * @param array<string, array<int,string>> $maps    Source key of each entity, by kind and database ID.
	 * @return string Portable block markup.
	 */
	public static function to_portable( string $content, array $maps ): string {
		return self::rewrite(
			$content,
			static function ( ?string $kind, mixed $value ) use ( $maps ): ?string {
				$id = self::as_id( $value );
				return null !== $kind && null !== $id && isset( $maps[ $kind ][ $id ] ) ? $kind . ':' . $maps[ $kind ][ $id ] : null;
			}
		);
	}

	/**
	 * Replaces portable references with database IDs.
	 *
	 * @param string             $content Portable block markup.
	 * @param array<string, int> $ids     Database ID by reference, such as `page:about`.
	 * @return string Block markup for the importing site; references missing from the map are left unchanged.
	 */
	public static function to_wordpress( string $content, array $ids ): string {
		return self::rewrite(
			$content,
			static fn( ?string $kind, mixed $value ): ?int => is_string( $value ) && isset( $ids[ $value ] ) ? $ids[ $value ] : null
		);
	}

	/**
	 * Replaces the values at every reference location that a callback converts.
	 *
	 * @param string   $content Block markup.
	 * @param callable $convert Receives the location's kind (null when source cannot name it) and its value; returns the new value, or null to keep it.
	 * @return string The markup with only the attributes that changed re-encoded.
	 */
	private static function rewrite( string $content, callable $convert ): string {
		return (string) preg_replace_callback(
			BlockComments::DELIMITER,
			static function ( array $block ) use ( $convert ): string {
				$attributes = json_decode( $block['attrs'], true );
				if ( ! is_array( $attributes ) ) {
					return $block[0];
				}
				// Changes grouped by top-level attribute, which is the unit that gets re-encoded.
				$changes = array();
				foreach ( self::locations( BlockComments::qualify( $block['name'] ), $attributes ) as $location ) {
					$value = $convert( $location['kind'], $location['value'] );
					if ( is_int( $value ) && $location['string'] ) {
						$value = (string) $value;
					}
					if ( null !== $value ) {
						$path              = $location['path'];
						$key               = (string) array_shift( $path );
						$changes[ $key ][] = array(
							'path'  => $path,
							'value' => $value,
						);
					}
				}
				$attrs = $block['attrs'];
				foreach ( $changes as $key => $key_changes ) {
					$attrs = BlockAttributes::set( $attrs, $key, $key_changes );
				}

				return str_replace( $block['attrs'], $attrs, $block[0] );
			},
			$content
		);
	}

	/**
	 * Reads a value as a database ID.
	 *
	 * @param mixed $value Attribute value.
	 * @return int|null The ID for a positive integer or a string of digits, as WordPress casts them; otherwise null.
	 */
	private static function as_id( mixed $value ): ?int {
		if ( is_string( $value ) && 1 === preg_match( '/^[0-9]+$/', $value ) ) {
			$value = (int) $value;
		}

		return is_int( $value ) && $value > 0 ? $value : null;
	}

	/**
	 * Tells whether a string is a portable reference.
	 *
	 * @param string $value Attribute value.
	 * @return bool Whether it starts with a kind and a colon.
	 */
	private static function is_reference( string $value ): bool {
		$parts = explode( ':', $value, 2 );

		return 2 === count( $parts ) && '' !== $parts[1]
			&& ( in_array( $parts[0], self::KINDS, true ) || 1 === preg_match( '/^(?:type|term)\.[a-z0-9_-]+$/', $parts[0] ) );
	}

	/**
	 * Lists the values in a block's attributes that point at another entity.
	 *
	 * @param string               $name       Qualified block name.
	 * @param array<string, mixed> $attributes Decoded block attributes.
	 * @return array<int, array{path: array<int, string|int>, kind: string|null, value: mixed, string: bool}> Where each value is (object keys and list indexes), the kind of entity it names or null when source cannot name it, the value, and whether WordPress needs the ID as a string. Empty values are left out.
	 */
	private static function locations( string $name, array $attributes ): array {
		$slots = array();
		switch ( $name ) {
			case 'core/block':
				$slots[] = array( array( 'ref' ), 'pattern' );
				break;
			case 'core/navigation':
				$slots[] = array( array( 'ref' ), 'navigation' );
				break;
			case 'core/page-list':
				$slots[] = array( array( 'parentPageID' ), 'page' );
				break;
			case 'core/navigation-link':
			case 'core/navigation-submenu':
				$slots[] = array( array( 'id' ), self::link_kind( $attributes ) );
				break;
			case 'core/latest-posts':
				$categories = $attributes['categories'] ?? null;
				if ( is_array( $categories ) ) {
					foreach ( $categories as $index => $category ) {
						$slots[] = array( array( 'categories', $index, 'id' ), 'category' );
					}
				} else {
					// The legacy form: one ID as a string, which WordPress migrates when rendering only while it is a string.
					$slots[] = array( array( 'categories' ), 'category', true );
				}
				break;
			case 'core/query':
				$slots = self::query_slots( $attributes['query'] ?? null );
				break;
			case 'core/terms-query':
				$include = $attributes['termQuery']['include'] ?? null;
				// The block lists categories until a taxonomy is chosen.
				$kind = self::term_kind( $attributes['termQuery']['taxonomy'] ?? 'category' );
				foreach ( is_array( $include ) ? array_keys( $include ) : array() as $index ) {
					$slots[] = array( array( 'termQuery', 'include', $index ), $kind );
				}
				break;
		}

		$locations = array();
		foreach ( $slots as $slot ) {
			$value = self::at( $attributes, $slot[0] );
			if ( ! in_array( $value, array( 0, '', null ), true ) ) {
				$locations[] = array(
					'path'   => $slot[0],
					'kind'   => $slot[1],
					'value'  => $value,
					'string' => $slot[2] ?? false,
				);
			}
		}

		return $locations;
	}

	/**
	 * Lists the reference slots of a Query Loop's `query` attribute.
	 *
	 * @param mixed $query Decoded `query` attribute.
	 * @return array<int, array{0: array<int, string|int>, 1: string|null}> Path and kind of each slot.
	 */
	private static function query_slots( mixed $query ): array {
		if ( ! is_array( $query ) ) {
			return array();
		}
		$post_type = is_string( $query['postType'] ?? null ) ? $query['postType'] : 'post';
		$lists     = array(
			array( array( 'query', 'exclude' ), self::post_kind( $post_type ) ),
			// WordPress uses `parents` only for hierarchical types, which posts are not.
			array( array( 'query', 'parents' ), 'post' === $post_type ? null : self::post_kind( $post_type ) ),
			array( array( 'query', 'categoryIds' ), 'category' ),
			array( array( 'query', 'tagIds' ), 'tag' ),
		);

		$tax_query = $query['taxQuery'] ?? null;
		if ( is_array( $tax_query ) ) {
			// As in WordPress: any key other than `include` and `exclude` means the older form, keyed by taxonomy.
			$groups = array() !== array_diff( array_keys( $tax_query ), array( 'include', 'exclude' ) )
				? array( array( array( 'query', 'taxQuery' ), $tax_query ) )
				: array(
					array( array( 'query', 'taxQuery', 'include' ), $tax_query['include'] ?? null ),
					array( array( 'query', 'taxQuery', 'exclude' ), $tax_query['exclude'] ?? null ),
				);
			foreach ( $groups as list( $path, $taxonomies ) ) {
				foreach ( is_array( $taxonomies ) ? array_keys( $taxonomies ) : array() as $taxonomy ) {
					$lists[] = array( array_merge( $path, array( (string) $taxonomy ) ), self::term_kind( (string) $taxonomy ) );
				}
			}
		}

		$slots = array();
		foreach ( $lists as list( $path, $kind ) ) {
			$items = self::at( array( 'query' => $query ), $path );
			foreach ( is_array( $items ) ? array_keys( $items ) : array() as $index ) {
				$slots[] = array( array_merge( $path, array( $index ) ), $kind );
			}
		}

		return $slots;
	}

	/**
	 * Reads a nested value.
	 *
	 * @param array<string, mixed>   $attributes Decoded attributes.
	 * @param array<int, string|int> $path       Object keys and list indexes.
	 * @return mixed The value, or null when the path does not exist.
	 */
	private static function at( array $attributes, array $path ): mixed {
		$node = $attributes;
		foreach ( $path as $step ) {
			if ( ! is_array( $node ) || ! array_key_exists( $step, $node ) ) {
				return null;
			}
			$node = $node[ $step ];
		}

		return $node;
	}

	/**
	 * Says which kind of entity a menu link points at.
	 *
	 * @param array<string, mixed> $attributes Decoded attributes of a navigation link.
	 * @return string|null Reference kind, or null for a link that does not say what it points at.
	 */
	private static function link_kind( array $attributes ): ?string {
		$kind = $attributes['kind'] ?? '';
		$type = $attributes['type'] ?? '';
		if ( 'post-type' === $kind ) {
			return self::post_kind( $type );
		}
		if ( 'taxonomy' === $kind ) {
			return self::term_kind( $type );
		}

		return null;
	}

	/**
	 * Gives the reference kind of a post type.
	 *
	 * @param mixed $post_type Post type name.
	 * @return string|null `page`, `post`, or a custom type's kind; null when it is not a post type name.
	 *                     Documentation pages are named by their path, like pages.
	 */
	private static function post_kind( mixed $post_type ): ?string {
		if ( ! is_string( $post_type ) || ! SourceFields::is_type_name( $post_type ) ) {
			return null;
		}

		return array(
			'page'             => 'page',
			'post'             => 'post',
			DocsPostType::NAME => 'page',
		)[ $post_type ] ?? self::TYPE_PREFIX . $post_type;
	}

	/**
	 * Gives the reference kind of a taxonomy.
	 *
	 * @param mixed $taxonomy Taxonomy name; menu links say `tag` where queries say `post_tag`.
	 * @return string|null `category`, `tag`, or a custom taxonomy's kind; null when it is not a taxonomy name.
	 */
	private static function term_kind( mixed $taxonomy ): ?string {
		if ( ! is_string( $taxonomy ) || ! SourceFields::is_type_name( $taxonomy ) ) {
			return null;
		}

		return array(
			'category' => 'category',
			'tag'      => 'tag',
			'post_tag' => 'tag',
		)[ $taxonomy ] ?? self::TERM_PREFIX . $taxonomy;
	}
}
