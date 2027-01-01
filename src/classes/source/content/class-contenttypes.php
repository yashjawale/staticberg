<?php
/**
 * Names the custom post types and taxonomies that source carries.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

use Staticberg\Build\PublicPostTypes;

/**
 * Plugins and themes register these, so they exist only while that code is active; Staticberg defines none.
 */
final class ContentTypes {
	/**
	 * Lists the custom post types whose items source carries: the ones a build gives pages to.
	 *
	 * Documentation pages are left out because their Markdown files are their source. A type without public pages is
	 * left out too, so that nothing the site does not show ends up in a public repository.
	 *
	 * @return list<string> Post type names.
	 */
	public static function post_types(): array {
		return array_values( array_diff( PublicPostTypes::custom(), array( DocsPostType::NAME ) ) );
	}

	/**
	 * Lists the public custom taxonomies of anything source carries, including posts and pages.
	 *
	 * @return list<string> Taxonomy names.
	 */
	public static function taxonomies(): array {
		$carried    = array_merge( array( ContentDocument::POST, ContentDocument::PAGE ), self::post_types() );
		$taxonomies = get_taxonomies(
			array(
				'public'   => true,
				'_builtin' => false,
			),
			'objects'
		);

		return array_keys( array_filter( $taxonomies, static fn( \WP_Taxonomy $taxonomy ): bool => array() !== array_intersect( (array) $taxonomy->object_type, $carried ) ) );
	}

	/**
	 * Requires every post type and taxonomy the source uses to be registered on this site, before it changes.
	 *
	 * @param Source $source Validated source.
	 * @throws SourceException With code `missing_type` when one is not registered, or `invalid_file` when a file is nested but its type has no parents.
	 */
	public function assert_registered( Source $source ): void {
		$taxonomies = self::taxonomies();
		foreach ( array_keys( $source->taxonomies ) as $taxonomy ) {
			if ( ! in_array( (string) $taxonomy, $taxonomies, true ) ) {
				/* translators: %s: taxonomy name. */
				throw $this->missing( sprintf( __( 'The taxonomy "%s" is not registered on this site. Activate the plugin or theme that registers it, then import again.', 'staticberg' ), $taxonomy ), TaxonomiesDocument::PATH );
			}
		}

		$types = self::post_types();
		foreach ( $source->documents as $document ) {
			if ( ContentDocument::POST !== $document->type && ContentDocument::PAGE !== $document->type ) {
				if ( ! in_array( $document->type, $types, true ) ) {
					/* translators: %s: post type name. */
					throw $this->missing( sprintf( __( 'The post type "%s" is not registered on this site. Activate the plugin or theme that registers it, then import again.', 'staticberg' ), $document->type ), $document->file_path() );
				}
				if ( '' !== $document->parent_path() && ! is_post_type_hierarchical( $document->type ) ) {
					/* translators: %s: post type name. */
					throw SourceException::create( 'invalid_file', sprintf( __( 'Items of the post type "%s" cannot have a parent, so this file cannot be in a subfolder.', 'staticberg' ), $document->type ), $document->file_path() );
				}
			}
			foreach ( array_keys( $document->terms ) as $taxonomy ) {
				if ( ! is_object_in_taxonomy( $document->type, (string) $taxonomy ) ) {
					/* translators: 1: taxonomy name, 2: post type name. */
					throw $this->missing( sprintf( __( 'The taxonomy "%1$s" is not registered for the post type "%2$s" on this site.', 'staticberg' ), $taxonomy, $document->type ), $document->file_path() );
				}
			}
		}
	}

	/**
	 * Builds the failure for a type or taxonomy this site does not have.
	 *
	 * @param string $message Explanation.
	 * @param string $file    Affected source path.
	 * @return SourceException
	 */
	private function missing( string $message, string $file ): SourceException {
		return SourceException::create( 'missing_type', $message, $file );
	}
}
