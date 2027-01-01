<?php
/**
 * Imports categories, tags, and the terms of custom taxonomies.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Creates terms parents-first, reusing any that already exist: the default category that every site has, and terms
 * a plugin creates for its own taxonomy when it is activated.
 */
final class TermImporter {
	/**
	 * Imports every taxonomy.
	 *
	 * @param array<int, array<string, string>>                $categories Category terms.
	 * @param array<int, array<string, string>>                $tags       Tag terms.
	 * @param array<string, array<int, array<string, string>>> $taxonomies Terms of custom taxonomies, by taxonomy.
	 * @return array<string, array<string, int>> Term IDs by taxonomy and slug, always including `category` and `post_tag`.
	 * @throws SourceException With code `import_failed` when WordPress rejects a term.
	 */
	public function import( array $categories, array $tags, array $taxonomies = array() ): array {
		$ids = array();
		foreach ( array(
			'category' => $categories,
			'post_tag' => $tags,
		) + $taxonomies as $taxonomy => $terms ) {
			$ids[ $taxonomy ] = $this->import_taxonomy( $terms, (string) $taxonomy );
		}

		return $ids;
	}

	/**
	 * Creates the terms of one taxonomy.
	 *
	 * @param array<int, array<string, string>> $terms    Terms, in any order.
	 * @param string                            $taxonomy Taxonomy name.
	 * @return array<string, int> Term IDs by slug.
	 * @throws SourceException With code `import_failed` when WordPress rejects a term.
	 */
	private function import_taxonomy( array $terms, string $taxonomy ): array {
		$ids = array();
		// A child can only be created after its parent, so repeat until every term is placed. Validation ruled out unknown parents and cycles.
		while ( array() !== $terms ) {
			foreach ( $terms as $index => $term ) {
				if ( '' === $term['parent'] || isset( $ids[ $term['parent'] ] ) ) {
					$ids[ $term['slug'] ] = $this->save( $term, $taxonomy, $ids[ $term['parent'] ] ?? 0 );
					unset( $terms[ $index ] );
				}
			}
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
