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
	 * The declared theme must already be active; import never installs code.
	 *
	 * @param string $source_path           Source directory, or a ZIP archive of one.
	 * @param bool   $remove_sample_content Whether to delete WordPress's default sample content, which the caller has confirmed.
	 * @return array{posts: int, pages: int, categories: int, tags: int, media: int} Counts of imported records.
	 * @throws SourceException With a code describing the first problem; the message names the affected file when there is one.
	 */
	public function import( string $source_path, bool $remove_sample_content = false ): array {
		return SourceArchive::with_directory(
			$source_path,
			fn( string $directory ): array => $this->import_directory( $directory, $remove_sample_content )
		);
	}

	/**
	 * Validates an unpacked source and creates its records.
	 *
	 * @param string $directory             Source directory.
	 * @param bool   $remove_sample_content Whether deleting sample content is confirmed.
	 * @return array{posts: int, pages: int, categories: int, tags: int, media: int} Counts of imported records.
	 * @throws SourceException When validation or WordPress rejects the source.
	 */
	private function import_directory( string $directory, bool $remove_sample_content ): array {
		$source = ( new SourceReader() )->read( $directory );
		$media  = new MediaImporter();
		$media->assert_allowed( $source->media );
		$theme = new SiteTheme();
		$theme->assert_active( $source->theme, $source->theme_files );
		( new ImportGuard() )->prepare( $remove_sample_content );

		$settings = new SiteSettings();
		$settings->apply_general( $source->settings );
		$media_ids = $media->import( $source->media );
		$term_ids  = ( new TermImporter() )->import( $source->categories, $source->tags );
		$page_ids  = ( new DocumentImporter( $media_ids, $term_ids ) )->import( $source->documents );
		$settings->apply_homepage( $source->settings, $page_ids );
		// The next export of this site reuses the declaration, so the user does not have to supply it again.
		$theme->save( $source->theme );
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
	}
}
