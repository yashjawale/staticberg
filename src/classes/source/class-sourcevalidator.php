<?php
/**
 * Cross-file checks for a portable source tree.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Verifies that every reference in a source resolves, so import never fails halfway on bad source.
 */
final class SourceValidator {
	/**
	 * Checks references, uniqueness, and unsupported block attributes.
	 *
	 * @param Source $source Source model whose individual files are already valid.
	 * @throws SourceException With code `missing_reference`, `path_collision`, or `unsupported_feature`, naming the affected file.
	 */
	public function validate( Source $source ): void {
		$category_slugs = array_column( $source->categories, 'slug' );
		$tag_slugs      = array_column( $source->tags, 'slug' );
		$page_paths     = array();
		$seen           = array();

		foreach ( $source->documents as $document ) {
			$file = $document->file_path();
			// WordPress slugs are lowercase and case-insensitive file systems merge names, so compare case-folded.
			$key = $document->type . ':' . mb_strtolower( $document->path );
			if ( isset( $seen[ $key ] ) ) {
				throw SourceException::create( 'path_collision', sprintf( /* translators: %s: other source file. */ __( 'This file has the same slug as %s, ignoring letter case.', 'staticberg' ), $seen[ $key ] ), $file );
			}
			$seen[ $key ] = $file;
			if ( ContentDocument::PAGE === $document->type ) {
				$page_paths[ $document->path ] = true;
			}
		}

		foreach ( $source->documents as $document ) {
			$file = $document->file_path();
			if ( '' !== $document->parent_path() && ! isset( $page_paths[ $document->parent_path() ] ) ) {
				throw $this->missing( $file, sprintf( /* translators: %s: page path. */ __( 'The parent page "%s" does not exist; add content/pages/<path>.html for it.', 'staticberg' ), $document->parent_path() ) );
			}
			foreach ( array_diff( $document->categories, $category_slugs ) as $slug ) {
				throw $this->missing( $file, sprintf( /* translators: %s: category slug. */ __( 'The category "%s" is not defined in .staticberg/taxonomies.json.', 'staticberg' ), $slug ) );
			}
			foreach ( array_diff( $document->tags, $tag_slugs ) as $slug ) {
				throw $this->missing( $file, sprintf( /* translators: %s: tag slug. */ __( 'The tag "%s" is not defined in .staticberg/taxonomies.json.', 'staticberg' ), $slug ) );
			}
			$this->assert_media( $source, $document, $file );

			$problems = UnsupportedBlocks::find( $document->content );
			if ( array() !== $problems ) {
				throw SourceException::create( 'unsupported_feature', implode( ' ', $problems ), $file );
			}
		}

		$this->assert_homepage( $source->settings, $page_paths );
	}

	/**
	 * Checks that the media a document references exists in source.
	 *
	 * @param Source          $source   Source model.
	 * @param ContentDocument $document Document to check.
	 * @param string          $file     Document's source path.
	 * @throws SourceException With code `missing_reference` when a referenced file is not in `public/media/`.
	 */
	private function assert_media( Source $source, ContentDocument $document, string $file ): void {
		if ( '' !== $document->featured_image && ! isset( $source->media[ $document->featured_image ] ) ) {
			throw $this->missing( $file, sprintf( /* translators: %s: media path. */ __( 'The featured image "%s" does not exist.', 'staticberg' ), $document->featured_image ) );
		}
		foreach ( MediaReferences::find_portable_ids( $document->content ) as $path ) {
			if ( ! isset( $source->media[ $path ] ) ) {
				throw $this->missing( $file, sprintf( /* translators: %s: media path. */ __( 'The media file "%s" does not exist.', 'staticberg' ), $path ) );
			}
		}
		foreach ( MediaReferences::find_portable_urls( $document->content ) as $path ) {
			// A generated size such as photo-1024x683.jpg is satisfied by the main file, photo.jpg.
			if ( array() === array_filter( MediaReferences::main_file_candidates( $path ), static fn( string $candidate ): bool => isset( $source->media[ $candidate ] ) ) ) {
				throw $this->missing( $file, sprintf( /* translators: %s: media path. */ __( 'The media file "%s" does not exist.', 'staticberg' ), $path ) );
			}
		}
	}

	/**
	 * Checks that the front page and posts page exist as pages.
	 *
	 * @param array<string, mixed> $settings   Normalized site settings.
	 * @param array<string, true>  $page_paths Set of page paths in source.
	 * @throws SourceException With code `missing_reference` when a selected page does not exist.
	 */
	private function assert_homepage( array $settings, array $page_paths ): void {
		foreach ( array( 'page', 'postsPage' ) as $key ) {
			$path = $settings['homepage'][ $key ] ?? '';
			if ( '' !== $path && ! isset( $page_paths[ $path ] ) ) {
				throw $this->missing(
					SiteSettingsDocument::PATH,
					sprintf(
						/* translators: %s: page path. */
						__( 'The homepage setting refers to the page "%s", which does not exist in content/pages/.', 'staticberg' ),
						$path
					)
				);
			}
		}
	}

	/**
	 * Builds a missing-reference failure.
	 *
	 * @param string $file    Affected source path.
	 * @param string $message Explanation.
	 * @return SourceException
	 */
	private function missing( string $file, string $message ): SourceException {
		return SourceException::create( 'missing_reference', $message, $file );
	}
}
