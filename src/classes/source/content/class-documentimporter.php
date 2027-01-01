<?php
/**
 * Imports posts, pages, and custom post type items.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Creates published posts, pages, and custom post type items, resolving media references to this site's IDs and URLs.
 *
 * References to other entities stay portable here and are completed by {@see ReferenceResolver}.
 */
final class DocumentImporter {
	/**
	 * Creates an importer.
	 *
	 * @param array<string, int>                $media_ids Attachment IDs by portable media path.
	 * @param array<string, array<string, int>> $term_ids  Term IDs by taxonomy and slug.
	 */
	public function __construct(
		private readonly array $media_ids,
		private readonly array $term_ids
	) {}

	/**
	 * Imports documents, type by type and parents before children.
	 *
	 * @param ContentDocument[] $documents Posts, pages, and custom post type items.
	 * @return array<string, array<string, int>> Post IDs by post type and then by slug or path.
	 * @throws SourceException With code `import_failed` when WordPress rejects or alters a record.
	 */
	public function import( array $documents ): array {
		// Order by type then depth so an item's parent always exists first.
		usort(
			$documents,
			static fn( ContentDocument $a, ContentDocument $b ): int => array( $a->type, substr_count( $a->path, '/' ), $a->path ) <=> array( $b->type, substr_count( $b->path, '/' ), $b->path )
		);

		$ids = array();
		foreach ( $documents as $document ) {
			$ids[ $document->type ][ $document->path ] = $this->insert( $document, $ids[ $document->type ][ $document->parent_path() ] ?? 0 );
		}

		return $ids;
	}

	/**
	 * Inserts one document.
	 *
	 * @param ContentDocument $document  Document to import.
	 * @param int             $parent_id Parent post ID, or zero.
	 * @return int Post ID.
	 * @throws SourceException With code `import_failed` when WordPress rejects the record or changes its slug or status.
	 */
	private function insert( ContentDocument $document, int $parent_id ): int {
		$file    = $document->file_path();
		$gmt     = ( new \DateTimeImmutable( $document->date ) )->format( 'Y-m-d H:i:s' );
		$content = $this->to_wordpress( $document->content );

		$arguments = array(
			'post_type'     => $document->type,
			'post_status'   => 'publish',
			'post_name'     => $document->slug(),
			'post_title'    => $document->title,
			'post_content'  => $content,
			'post_excerpt'  => $document->excerpt,
			'post_date'     => get_date_from_gmt( $gmt ),
			'post_date_gmt' => $gmt,
			'post_parent'   => $parent_id,
			'menu_order'    => $document->menu_order,
		);
		if ( '' !== $document->template ) {
			$arguments['page_template'] = $document->template;
		}

		// wp_insert_post() unslashes its input, so slash it first to keep backslashes and quotes intact.
		$post_id = wp_insert_post( wp_slash( $arguments ), true );
		if ( is_wp_error( $post_id ) ) {
			throw SourceException::from_wp_error( $post_id, $file );
		}

		$post = get_post( $post_id );
		// WordPress silently changes a slug that collides with a reserved name, and schedules posts dated in the future.
		if ( rawurldecode( $post->post_name ) !== $document->slug() ) {
			throw SourceException::create( 'import_failed', sprintf( /* translators: %s: slug WordPress chose. */ __( 'WordPress cannot use this filename as a slug; it would become "%s". Rename the file.', 'staticberg' ), rawurldecode( $post->post_name ) ), $file );
		}
		if ( 'publish' !== $post->post_status ) {
			throw SourceException::create( 'import_failed', __( 'The date is in the future, so WordPress would schedule the item instead of publishing it.', 'staticberg' ), $file );
		}

		$this->assign_terms( $post_id, $document->categories, 'category' );
		$this->assign_terms( $post_id, $document->tags, 'post_tag' );
		foreach ( $document->terms as $taxonomy => $slugs ) {
			$this->assign_terms( $post_id, $slugs, (string) $taxonomy );
		}
		$this->add_fields( $post_id, $document );
		if ( '' !== $document->featured_image ) {
			set_post_thumbnail( $post_id, $this->media_ids[ $document->featured_image ] );
		}
		if ( $document->sticky ) {
			stick_post( $post_id );
		}
		if ( '' !== $document->format ) {
			$result = set_post_format( $post_id, $document->format );
			if ( is_wp_error( $result ) ) {
				throw SourceException::from_wp_error( $result, $file );
			}
		}

		return $post_id;
	}

	/**
	 * Points portable media and links at this site.
	 *
	 * @param string $portable Portable markup or text.
	 * @return string Text for this site.
	 */
	private function to_wordpress( string $portable ): string {
		return MediaReferences::to_wordpress( SiteLinks::to_wordpress( $portable, home_url() ), wp_get_upload_dir()['baseurl'], $this->media_ids );
	}

	/**
	 * Saves the custom fields of a document, which {@see CustomFields::assert_registered()} has checked.
	 *
	 * @param int             $post_id  Post ID.
	 * @param ContentDocument $document Document that was inserted.
	 * @throws SourceException With code `import_failed` when WordPress does not save a value.
	 */
	private function add_fields( int $post_id, ContentDocument $document ): void {
		if ( array() === $document->meta ) {
			return;
		}
		$fields = CustomFields::registered( $document->type );
		// Quoted while converting, as a value may be a bare address.
		$change = fn( string $text ): string => substr( $this->to_wordpress( '"' . $text . '"' ), 1, -1 );
		foreach ( $document->meta as $key => $value ) {
			// A plugin may have saved a default when the post was inserted; the source's values replace it.
			delete_post_meta( $post_id, (string) $key );
			foreach ( $fields[ $key ]['single'] ? array( $value ) : $value as $item ) {
				// add_post_meta() unslashes its input, as wp_insert_post() does.
				if ( false === add_post_meta( $post_id, (string) $key, wp_slash( CustomFields::map_text( $item, $change ) ) ) ) {
					/* translators: %s: custom field name. */
					throw SourceException::create( 'import_failed', sprintf( __( 'WordPress did not save the custom field "%s".', 'staticberg' ), $key ), $document->file_path() );
				}
			}
		}
	}

	/**
	 * Assigns terms to a post, leaving WordPress's default category in place when none are given.
	 *
	 * @param int      $post_id  Post ID.
	 * @param string[] $slugs    Term slugs.
	 * @param string   $taxonomy Taxonomy name.
	 */
	private function assign_terms( int $post_id, array $slugs, string $taxonomy ): void {
		if ( array() !== $slugs ) {
			// Integers are read as term IDs; strings would be read as names.
			wp_set_object_terms( $post_id, array_map( fn( string $slug ): int => $this->term_ids[ $taxonomy ][ $slug ], $slugs ), $taxonomy );
		}
	}
}
