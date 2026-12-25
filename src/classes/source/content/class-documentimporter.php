<?php
/**
 * Imports posts and pages.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Creates published posts and pages, resolving media references to this site's IDs and URLs.
 *
 * References to other entities stay portable here and are completed by {@see ReferenceResolver}.
 */
final class DocumentImporter {
	/**
	 * Creates an importer.
	 *
	 * @param array<string, int>                                                $media_ids Attachment IDs by portable media path.
	 * @param array{category: array<string, int>, post_tag: array<string, int>} $term_ids Term IDs by taxonomy and slug.
	 */
	public function __construct(
		private readonly array $media_ids,
		private readonly array $term_ids
	) {}

	/**
	 * Imports documents, pages before posts and parents before children.
	 *
	 * @param ContentDocument[] $documents Posts and pages.
	 * @return array{pages: array<string, int>, posts: array<string, int>} Page IDs by page path and post IDs by slug.
	 * @throws SourceException With code `import_failed` when WordPress rejects or alters a record.
	 */
	public function import( array $documents ): array {
		// Order by type then depth so a page's parent always exists first.
		usort(
			$documents,
			static fn( ContentDocument $a, ContentDocument $b ): int => array( $a->type, substr_count( $a->path, '/' ), $a->path ) <=> array( $b->type, substr_count( $b->path, '/' ), $b->path )
		);

		$page_ids = array();
		$post_ids = array();
		foreach ( $documents as $document ) {
			$post_id = $this->insert( $document, $page_ids[ $document->parent_path() ] ?? 0 );
			if ( ContentDocument::PAGE === $document->type ) {
				$page_ids[ $document->path ] = $post_id;
			} else {
				$post_ids[ $document->path ] = $post_id;
			}
		}

		return array(
			'pages' => $page_ids,
			'posts' => $post_ids,
		);
	}

	/**
	 * Inserts one document.
	 *
	 * @param ContentDocument $document  Document to import.
	 * @param int             $parent_id Parent page ID, or zero.
	 * @return int Post ID.
	 * @throws SourceException With code `import_failed` when WordPress rejects the record or changes its slug or status.
	 */
	private function insert( ContentDocument $document, int $parent_id ): int {
		$file    = $document->file_path();
		$gmt     = ( new \DateTimeImmutable( $document->date ) )->format( 'Y-m-d H:i:s' );
		$content = MediaReferences::to_wordpress( SiteLinks::to_wordpress( $document->content, home_url() ), wp_get_upload_dir()['baseurl'], $this->media_ids );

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
