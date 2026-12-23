<?php
/**
 * Imports categories and tags.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Creates terms parents-first, reusing the default category that every site already has.
 */
final class TermImporter {
	/**
	 * Imports both taxonomies.
	 *
	 * @param array<int, array<string, string>> $categories Category terms.
	 * @param array<int, array<string, string>> $tags       Tag terms.
	 * @return array{category: array<string, int>, post_tag: array<string, int>} Term IDs by taxonomy and slug.
	 * @throws SourceException With code `import_failed` when WordPress rejects a term.
	 */
	public function import( array $categories, array $tags ): array {
		$ids = array(
			'category' => array(),
			'post_tag' => array(),
		);

		// A child can only be created after its parent, so repeat until every category is placed. Validation ruled out unknown parents and cycles.
		$pending = $categories;
		while ( array() !== $pending ) {
			foreach ( $pending as $index => $term ) {
				if ( '' === $term['parent'] || isset( $ids['category'][ $term['parent'] ] ) ) {
					$ids['category'][ $term['slug'] ] = $this->save( $term, 'category', $ids['category'][ $term['parent'] ] ?? 0 );
					unset( $pending[ $index ] );
				}
			}
		}
		foreach ( $tags as $term ) {
			$ids['post_tag'][ $term['slug'] ] = $this->save( $term, 'post_tag' );
		}

		return $ids;
	}

	/**
	 * Creates a term, or updates the existing one with the same slug.
	 *
	 * @param array<string, string> $term      Term to save.
	 * @param string                $taxonomy  Taxonomy name.
	 * @param int                   $parent_id Parent term ID, or zero.
	 * @param string                $file      Source path, named in diagnostics.
	 * @return int Term ID.
	 * @throws SourceException With code `import_failed` when WordPress rejects the term.
	 */
	public function save( array $term, string $taxonomy, int $parent_id = 0, string $file = TaxonomiesDocument::PATH ): int {
		$arguments = array(
			'slug'        => $term['slug'],
			'description' => $term['description'],
			'parent'      => $parent_id,
		);
		$existing  = get_term_by( 'slug', $term['slug'], $taxonomy );
		// WordPress expects slashed input for term names and arguments.
		$result = $existing instanceof \WP_Term
			? wp_update_term( $existing->term_id, $taxonomy, wp_slash( $arguments + array( 'name' => $term['name'] ) ) )
			: wp_insert_term( wp_slash( $term['name'] ), $taxonomy, wp_slash( $arguments ) );
		if ( is_wp_error( $result ) ) {
			throw SourceException::from_wp_error( $result, $file );
		}

		return (int) $result['term_id'];
	}
}
