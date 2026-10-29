<?php
/**
 * Rewrites synced-pattern references between WordPress IDs and portable UUIDs.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

/**
 * Keeps core/block references independent of target-site database IDs.
 */
final class PortablePatternReferences {
	private const PATTERN_ID_META = '_staticberg_source_pattern_id';

	/**
	 * Finds local wp_block IDs referenced by markup, including nested blocks.
	 *
	 * @param string $markup Gutenberg markup.
	 * @return list<int> Unique referenced pattern post IDs.
	 * @throws \RuntimeException When WordPress block parsing is unavailable or a reference is malformed.
	 */
	public function referenced_post_ids( string $markup ): array {
		if ( ! function_exists( 'parse_blocks' ) ) {
			throw new \RuntimeException( 'WordPress block parsing is unavailable.' );
		}
		$ids    = array();
		$blocks = parse_blocks( $markup );
		$this->collect_referenced_post_ids( $blocks, $ids );
		$ids = array_map( 'intval', array_keys( $ids ) );
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}

	/**
	 * Converts local core/block references to stable portable IDs.
	 *
	 * @param string $markup Gutenberg markup.
	 * @return string Markup with portable pattern references.
	 * @throws \InvalidArgumentException When a reference points to an unmapped pattern.
	 */
	public function to_portable( string $markup ): string {
		return $this->transform(
			$markup,
			static function ( int|string $reference ): string {
				// Already-portable tokens pass through; numeric block refs are looked up as local pattern post IDs.
				if ( is_string( $reference ) && preg_match( '/^staticberg-pattern:\/\/[0-9a-f-]{36}$/i', $reference ) ) {
					return $reference;
				}
				$post_id     = (int) $reference;
				$portable_id = get_post_meta( $post_id, self::PATTERN_ID_META, true );
				if ( ! is_string( $portable_id ) || ! wp_is_uuid( $portable_id, 4 ) ) {
					throw new \InvalidArgumentException( 'A synced pattern reference is not mapped to a portable pattern ID.' );
				}
				return 'staticberg-pattern://' . $portable_id;
			}
		);
	}

	/**
	 * Resolves portable references using IDs established by pattern preflight/apply.
	 *
	 * @param string             $markup Portable Gutenberg markup.
	 * @param array<string, int> $post_ids Portable pattern UUID to local post ID map.
	 * @return string Markup with target-site pattern references.
	 * @throws \InvalidArgumentException When a portable reference cannot be resolved.
	 */
	public function to_wordpress( string $markup, array $post_ids ): string {
		return $this->transform(
			$markup,
			static function ( int|string $reference ) use ( $post_ids ): int {
				// Accept only portable pattern tokens whose UUID has a mapped local post ID.
				if ( ! is_string( $reference ) || ! preg_match( '/^staticberg-pattern:\/\/([0-9a-f-]{36})$/i', $reference, $matches ) || ! isset( $post_ids[ $matches[1] ] ) ) {
					throw new \InvalidArgumentException( 'A portable synced-pattern reference cannot be resolved.' );
				}
				return $post_ids[ $matches[1] ];
			}
		);
	}

	/**
	 * Rewrites portable pattern tokens in the markup fields of a theme customization plan.
	 *
	 * @param array<string, mixed>|null $customizations Portable customization document.
	 * @param array<string, int>        $post_ids Pattern UUID to local post ID map.
	 * @return array<string, mixed>|null Target-workspace customizations.
	 */
	public function customizations_to_wordpress( ?array $customizations, array $post_ids ): ?array {
		if ( null === $customizations ) {
			return null;
		}
		foreach ( array( 'templates', 'parts' ) as $collection ) {
			foreach ( $customizations[ $collection ] ?? array() as $slug => $markup ) {
				$customizations[ $collection ][ $slug ] = $this->to_wordpress( $markup, $post_ids );
			}
		}
		foreach ( $customizations['navigation']['menus'] ?? array() as $index => $menu ) {
			$customizations['navigation']['menus'][ $index ]['content'] = $this->to_wordpress( $menu['content'], $post_ids );
		}
		return $customizations;
	}

	/**
	 * Converts database references to portable tokens in customization markup.
	 *
	 * @param array<string, mixed>|null $customizations Workspace customization document.
	 * @return array<string, mixed>|null Source-ready customization data.
	 */
	public function customizations_to_portable( ?array $customizations ): ?array {
		if ( null === $customizations ) {
			return null;
		}
		foreach ( array( 'templates', 'parts' ) as $collection ) {
			foreach ( $customizations[ $collection ] ?? array() as $slug => $markup ) {
				$customizations[ $collection ][ $slug ] = $this->to_portable( $markup );
			}
		}
		foreach ( $customizations['navigation']['menus'] ?? array() as $index => $menu ) {
			$customizations['navigation']['menus'][ $index ]['content'] = $this->to_portable( $menu['content'] );
		}
		return $customizations;
	}

	/**
	 * Transforms core/block ref attributes while preserving all other blocks.
	 *
	 * @param string   $markup Gutenberg markup.
	 * @param callable $map Reference mapper.
	 * @return string Serialized block markup.
	 */
	private function transform( string $markup, callable $map ): string {
		// Skip block parsing when markup contains no core/block comment delimiter.
		if ( ! preg_match( '~<!--\s+wp:block(?:\s|\{|/|--)~', $markup ) ) {
			return $markup;
		}
		if ( ! function_exists( 'parse_blocks' ) || ! function_exists( 'serialize_blocks' ) ) {
			return $markup;
		}
		$blocks = parse_blocks( $markup );
		$this->transform_blocks( $blocks, $map );
		return serialize_blocks( $blocks );
	}

	/**
	 * Recursively maps synced-pattern block IDs.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed Gutenberg blocks, updated in place.
	 * @param callable                         $map Reference mapper.
	 */
	private function transform_blocks( array &$blocks, callable $map ): void {
		foreach ( $blocks as &$block ) {
			if ( 'core/block' === ( $block['blockName'] ?? null ) && isset( $block['attrs']['ref'] ) ) {
				$block['attrs']['ref'] = $map( $block['attrs']['ref'] );
			}
			if ( isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$this->transform_blocks( $block['innerBlocks'], $map );
			}
		}
		unset( $block );
	}

	/**
	 * Collects core/block ref attributes recursively.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @param array<int, true>                 $ids Referenced IDs, updated in place.
	 * @throws \RuntimeException When a local reference is malformed.
	 */
	private function collect_referenced_post_ids( array $blocks, array &$ids ): void {
		foreach ( $blocks as $block ) {
			if ( 'core/block' === ( $block['blockName'] ?? null ) && isset( $block['attrs']['ref'] ) ) {
				$reference = $block['attrs']['ref'];
				if ( ! is_int( $reference ) && ( ! is_string( $reference ) || ! ctype_digit( $reference ) ) ) {
					throw new \RuntimeException( 'Pattern adoption requires local numeric core/block references.' );
				}
				$ids[ (int) $reference ] = true;
			}
			if ( isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$this->collect_referenced_post_ids( $block['innerBlocks'], $ids );
			}
		}
	}
}
