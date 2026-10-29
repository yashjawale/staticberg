<?php
/**
 * Maps WordPress categories and tags to portable source UUIDs.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

use Staticberg\Cli\CLI;

/**
 * Keeps source taxonomy identifiers in local term metadata.
 */
final class PortableTermMapper {
	/**
	 * Term meta key used for portable entity IDs.
	 *
	 * @var string
	 */
	private const META_KEY = '_staticberg_source_id';

	/**
	 * Finds the WordPress category/tag associated with one portable entity ID.
	 *
	 * @param string $portable_id Portable UUID.
	 * @return array{term_id: int, taxonomy: string}|null Matching term or null.
	 * @throws \InvalidArgumentException When the ID is malformed.
	 * @throws \RuntimeException When the mapping is ambiguous.
	 */
	public function find( string $portable_id ): ?array {
		if ( ! wp_is_uuid( $portable_id, 4 ) ) {
			throw new \InvalidArgumentException( 'Portable term IDs must be UUID version 4 values.' );
		}
		$terms = get_terms(
			array(
				'taxonomy'   => array( 'category', 'post_tag' ),
				'hide_empty' => false,
				'number'     => 2,
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Exact portable-ID lookup prevents duplicate shared entities.
					array(
						'key' => self::META_KEY,
					'value'   => $portable_id,
				),
				),
			)
		);
		if ( is_wp_error( $terms ) ) {
			throw new \RuntimeException( 'WordPress could not look up a portable taxonomy entity.' );
		}
		if ( count( $terms ) > 1 ) {
			throw new \RuntimeException( 'A portable entity ID is assigned to multiple WordPress terms.' );
		}
		if ( empty( $terms ) ) {
			return null;
		}

		return array(
			'term_id'  => (int) $terms[0]->term_id,
			'taxonomy' => $terms[0]->taxonomy,
		);
	}

	/**
	 * Associates a term with a portable UUID without stealing another term's ID.
	 *
	 * @param int    $term_id WordPress term ID.
	 * @param string $portable_id Portable entity UUID.
	 * @throws \InvalidArgumentException When the term or ID is invalid.
	 * @throws \RuntimeException When the ID conflicts or cannot be saved.
	 */
	public function assign( int $term_id, string $portable_id ): void {
		if ( ! wp_is_uuid( $portable_id, 4 ) ) {
			throw new \InvalidArgumentException( 'Portable term IDs must be UUID version 4 values.' );
		}
		$term = get_term( $term_id );
		if ( ! $term instanceof \WP_Term || ! in_array( $term->taxonomy, array( 'category', 'post_tag' ), true ) ) {
			throw new \InvalidArgumentException( 'Portable entity IDs can only be assigned to categories and tags.' );
		}
		$match = $this->find( $portable_id );
		if ( null !== $match && $term_id !== $match['term_id'] ) {
			throw new \RuntimeException( 'The portable entity ID is already assigned to another WordPress term.' );
		}
		$current = get_term_meta( $term_id, self::META_KEY, true );
		if ( '' !== $current && $portable_id !== $current ) {
			throw new \RuntimeException( 'The WordPress term is already linked to a different portable entity.' );
		}
		if ( '' === $current ) {
			add_term_meta( $term_id, self::META_KEY, $portable_id, true );
		}
		if ( get_term_meta( $term_id, self::META_KEY, true ) !== $portable_id ) {
			throw new \RuntimeException( 'The portable term ID could not be saved.' );
		}
	}

	/**
	 * Returns or assigns a portable UUID for a public category/tag referenced by exported content.
	 *
	 * @param int $term_id WordPress term ID.
	 * @return string Stable portable UUID.
	 * @throws \InvalidArgumentException When the term is invalid or has an invalid parent chain.
	 * @throws \RuntimeException When the ID cannot be saved or is ambiguous.
	 */
	public function get_or_create( int $term_id ): string {
		$term = get_term( $term_id );
		if ( ! $term instanceof \WP_Term || ! in_array( $term->taxonomy, array( 'category', 'post_tag' ), true ) ) {
			throw new \InvalidArgumentException( 'Portable IDs can only be assigned to categories and tags.' );
		}
		$current_id = get_term_meta( $term_id, self::META_KEY, true );
		if ( '' !== $current_id ) {
			if ( ! is_string( $current_id ) || ! wp_is_uuid( $current_id, 4 ) ) {
				throw new \RuntimeException( 'The stored portable term ID is invalid.' );
			}
			$mapping = $this->find( $current_id );
			if ( null === $mapping || $term_id !== $mapping['term_id'] ) {
				throw new \RuntimeException( 'The portable term ID is assigned to a different WordPress term.' );
			}
			return $current_id;
		}
		if ( 'category' === $term->taxonomy && 0 < (int) $term->parent ) {
			$this->get_or_create( (int) $term->parent );
		}
		$portable_id = wp_generate_uuid4();
		$this->assign( $term_id, $portable_id );
		return $portable_id;
	}

	/**
	 * Lists portable IDs assigned to a post's supported categories and tags.
	 *
	 * @param int $post_id WordPress post/page ID.
	 * @return list<string> Sorted portable term IDs.
	 * @throws \InvalidArgumentException When an assigned term lacks a portable ID.
	 * @throws \RuntimeException When WordPress cannot read the assignments.
	 */
	public function portable_ids_for_post( int $post_id ): array {
		$terms = wp_get_object_terms( $post_id, array( 'category', 'post_tag' ) );
		if ( is_wp_error( $terms ) ) {
			throw new \RuntimeException( 'WordPress could not read content taxonomy assignments.' );
		}
		$ids = array();
		foreach ( $terms as $term ) {
			$portable_id = get_term_meta( $term->term_id, self::META_KEY, true );
			if ( ! is_string( $portable_id ) || ! wp_is_uuid( $portable_id, 4 ) ) {
				throw new \InvalidArgumentException( sprintf( 'Assigned %s term "%s" is not linked to a portable entity.', $term->taxonomy, $term->slug ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Taxonomy and slug originate from WordPress records; CLI adapters escape diagnostics.
			}
			$ids[] = $portable_id;
		}
		sort( $ids, SORT_STRING );
		return $ids;
	}

	/**
	 * Reads exact category/tag term assignments for rollback and replacement.
	 *
	 * @param int $post_id WordPress post/page ID.
	 * @return array{category: list<int>, post_tag: list<int>} Current term IDs.
	 * @throws \RuntimeException When WordPress cannot read assignments.
	 */
	public function assignments_for_post( int $post_id ): array {
		$assignments = array(
			'category' => array(),
			'post_tag' => array(),
		);
		foreach ( array_keys( $assignments ) as $taxonomy ) {
			$term_ids = wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'ids' ) );
			if ( is_wp_error( $term_ids ) ) {
				throw new \RuntimeException( 'WordPress could not read content taxonomy assignments.' );
			}
			$assignments[ $taxonomy ] = array_map( 'intval', $term_ids );
		}
		return $assignments;
	}

	/**
	 * Replaces supported category and tag assignments using mapped source IDs.
	 *
	 * @param int                                                  $post_id WordPress post/page ID.
	 * @param string[]                                             $portable_ids Source term UUIDs.
	 * @param array<string, array{term_id: int, taxonomy: string}> $term_map Resolved source term mappings.
	 * @throws \InvalidArgumentException When a portable reference is unresolved.
	 * @throws \RuntimeException When WordPress rejects an assignment.
	 */
	public function set_post_terms( int $post_id, array $portable_ids, array $term_map ): void {
		$by_taxonomy = array(
			'category' => array(),
			'post_tag' => array(),
		);
		foreach ( $portable_ids as $portable_id ) {
			if ( ! isset( $term_map[ $portable_id ] ) ) {
				throw new \InvalidArgumentException( 'A content term reference has no imported WordPress mapping.' );
			}
			$mapping                               = $term_map[ $portable_id ];
			$by_taxonomy[ $mapping['taxonomy'] ][] = $mapping['term_id'];
		}
		foreach ( $by_taxonomy as $taxonomy => $term_ids ) {
			$result = wp_set_object_terms( $post_id, $term_ids, $taxonomy, false );
			if ( is_wp_error( $result ) ) {
				throw new \RuntimeException( 'WordPress could not save content taxonomy assignments.' );
			}
		}
	}

	/**
	 * Restores exact database term assignments captured before an import update.
	 *
	 * @param int                                             $post_id WordPress post/page ID.
	 * @param array{category: list<int>, post_tag: list<int>} $assignments Captured term IDs.
	 * @return bool Whether all assignments were restored.
	 */
	public function restore_assignments( int $post_id, array $assignments ): bool {
		$success = true;
		foreach ( $assignments as $taxonomy => $term_ids ) {
			$result = wp_set_object_terms( $post_id, $term_ids, $taxonomy, false );
			if ( is_wp_error( $result ) ) {
				$success = false;
			}
		}
		return $success;
	}
}
