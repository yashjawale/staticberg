<?php
/**
 * Imports a portable source into an empty site.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Reads and validates a source directory or ZIP, then creates its records in an empty site.
 *
 * Everything that can be checked is checked before the site changes. There is deliberately no
 * rollback: if WordPress rejects a record midway, reset the site and import again.
 */
final class SourceImporter {
	/**
	 * Imports a source.
	 *
	 * @param string $source_path           Source directory, or a ZIP archive of one.
	 * @param bool   $remove_sample_content Whether to delete WordPress's default sample content, which the caller has confirmed.
	 * @return array{posts: int, pages: int, categories: int, tags: int, media: int} Counts of imported records.
	 * @throws SourceException With a code describing the first problem; the message names the affected file when there is one.
	 */
	public function import( string $source_path, bool $remove_sample_content = false ): array {
		$extracted = null;
		try {
			if ( is_dir( $source_path ) ) {
				$directory = $source_path;
			} elseif ( is_file( $source_path ) ) {
				$extracted = get_temp_dir() . 'staticberg-import-' . bin2hex( random_bytes( 8 ) );
				SourceArchive::extract( $source_path, $extracted );
				$directory = $extracted;
			} else {
				throw SourceException::create( 'io_error', __( 'The source must be an existing directory or ZIP file.', 'staticberg' ), $source_path );
			}

			$source = ( new SourceReader() )->read( $directory );
			$media  = new MediaImporter();
			$media->assert_allowed( $source->media );
			( new ImportGuard() )->prepare( $remove_sample_content );

			$settings = new SiteSettings();
			$settings->apply_general( $source->settings );
			$media_ids = $media->import( $source->media );
			$term_ids  = ( new TermImporter() )->import( $source->categories, $source->tags );
			$page_ids  = ( new DocumentImporter( $media_ids, $term_ids ) )->import( $source->documents );
			$settings->apply_homepage( $source->settings, $page_ids );
			// Do not flush here: taxonomies were registered at `init` without rewrite support because the permalink
			// structure was still plain, so rules generated in this process would lack category and tag archives.
			// Clearing the stored rules makes the next web request regenerate them from a correct registration.
			delete_option( 'rewrite_rules' );

			return array(
				'posts'      => count( $source->documents ) - count( $page_ids ),
				'pages'      => count( $page_ids ),
				'categories' => count( $source->categories ),
				'tags'       => count( $source->tags ),
				'media'      => count( $media_ids ),
			);
		} finally {
			if ( null !== $extracted ) {
				SourceFilesystem::remove_tree( $extracted );
			}
		}
	}
}
