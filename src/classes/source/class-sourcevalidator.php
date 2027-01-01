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
		$term_slugs     = array_map( static fn( array $terms ): array => array_column( $terms, 'slug' ), $source->taxonomies );
		$paths          = array( ContentDocument::PAGE => array() );
		$seen           = array();

		foreach ( $source->documents as $document ) {
			$file = $document->file_path();
			// WordPress slugs are lowercase and case-insensitive file systems merge names, so compare case-folded.
			$key = $document->type . ':' . mb_strtolower( $document->path );
			if ( isset( $seen[ $key ] ) ) {
				throw SourceException::create( 'path_collision', sprintf( /* translators: %s: other source file. */ __( 'This file has the same slug as %s, ignoring letter case.', 'staticberg' ), $seen[ $key ] ), $file );
			}
			$seen[ $key ]                                = $file;
			$paths[ $document->type ][ $document->path ] = true;
		}

		$this->assert_docs_routes( $source );
		// Markup and settings may point at a generated page like any other page.
		$paths[ ContentDocument::PAGE ] += $source->docs->page_paths();
		$page_paths                      = $paths[ ContentDocument::PAGE ];
		$known                           = $this->known_entities( $source, $paths );

		foreach ( $source->documents as $document ) {
			$file   = $document->file_path();
			$parent = $document->parent_path();
			if ( '' !== $parent && ! isset( $paths[ $document->type ][ $parent ] ) ) {
				throw $this->missing( $file, sprintf( /* translators: 1: parent path, 2: source file it needs. */ __( 'The parent "%1$s" does not exist; add %2$s for it.', 'staticberg' ), $parent, ContentDocument::file_path_for( $document->type, $parent ) ) );
			}
			foreach ( array_diff( $document->categories, $category_slugs ) as $slug ) {
				throw $this->missing( $file, sprintf( /* translators: %s: category slug. */ __( 'The category "%s" is not defined in .staticberg/taxonomies.json.', 'staticberg' ), $slug ) );
			}
			foreach ( array_diff( $document->tags, $tag_slugs ) as $slug ) {
				throw $this->missing( $file, sprintf( /* translators: %s: tag slug. */ __( 'The tag "%s" is not defined in .staticberg/taxonomies.json.', 'staticberg' ), $slug ) );
			}
			foreach ( $document->terms as $taxonomy => $slugs ) {
				foreach ( array_diff( $slugs, $term_slugs[ $taxonomy ] ?? array() ) as $slug ) {
					throw $this->missing( $file, sprintf( /* translators: 1: taxonomy name, 2: term slug. */ __( 'The "%1$s" term "%2$s" is not defined in .staticberg/taxonomies.json.', 'staticberg' ), $taxonomy, $slug ) );
				}
			}
			if ( '' !== $document->featured_image && ! isset( $source->media[ $document->featured_image ] ) ) {
				throw $this->missing( $file, sprintf( /* translators: %s: media path. */ __( 'The featured image "%s" does not exist.', 'staticberg' ), $document->featured_image ) );
			}
			$this->assert_markup( $source, $document->content, $file, $known );
			CustomFields::map_text(
				$document->meta,
				function ( string $text ) use ( $source, $file ): string {
					$this->assert_media( $source, '"' . $text . '"', $file );

					return $text;
				}
			);
		}

		$this->assert_design( $source, $known );
		$this->assert_homepage( $source->settings, $page_paths );
		// WordPress lists posts on a page only, so a documentation page cannot hold them.
		if ( isset( $source->docs->page_paths()[ $source->settings['homepage']['postsPage'] ?? '' ] ) ) {
			throw SourceException::create( 'unsupported_feature', __( 'A documentation page cannot be the posts page. Use a page in content/pages/.', 'staticberg' ), SiteSettingsDocument::PATH );
		}
	}

	/**
	 * Keeps each documentation section's addresses to its Markdown files.
	 *
	 * @param Source $source Source model.
	 * @throws SourceException With code `path_collision` when a page, post, or archive would share a section's address.
	 */
	private function assert_docs_routes( Source $source ): void {
		$sections = array_column( $source->docs->sections, 'directory' );
		if ( array() === $sections ) {
			return;
		}
		if ( in_array( DocsImporter::MENU_SLUG, array_column( $source->design->menus, 'slug' ), true ) ) {
			throw SourceException::create( 'path_collision', sprintf( /* translators: %s: menu slug. */ __( 'The menu slug "%s" is taken by the generated documentation menu. Rename this menu.', 'staticberg' ), DocsImporter::MENU_SLUG ), NavigationDocument::PATH );
		}

		foreach ( $source->documents as $document ) {
			$first = mb_strtolower( explode( '/', $document->path )[0] );
			// A post shares a page's address only when permalinks are the post name alone; a custom type's items are below its own address.
			$taken = ContentDocument::PAGE === $document->type
				|| ( ContentDocument::POST === $document->type && '/%postname%/' === ( $source->settings['permalinks']['structure'] ?? '' ) );
			if ( $taken && in_array( $first, $sections, true ) ) {
				throw SourceException::create( 'path_collision', sprintf( /* translators: %s: section folder. */ __( 'The address "%s" belongs to a Markdown documentation section. Rename this file or the section.', 'staticberg' ), $first ), $document->file_path() );
			}
		}

		foreach ( array(
			'categoryBase' => 'category',
			'tagBase'      => 'tag',
		) as $key => $fallback ) {
			$base = explode( '/', trim( $source->settings['permalinks'][ $key ] ?? '', '/' ) )[0];
			$base = '' === $base ? $fallback : $base;
			if ( in_array( $base, $sections, true ) ) {
				throw SourceException::create( 'path_collision', sprintf( /* translators: %s: section folder. */ __( 'The documentation section "%s" uses the address of the category or tag archives.', 'staticberg' ), $base ), SiteSettingsDocument::PATH );
			}
		}
	}

	/**
	 * Lists the entities that references in markup can name.
	 *
	 * @param Source                             $source Source model.
	 * @param array<string, array<string, true>> $paths  Set of source paths by post type, including generated pages.
	 * @return array<string, array<string, true>> Sets of source keys by kind, see {@see EntityReferences}.
	 */
	private function known_entities( Source $source, array $paths ): array {
		$menus = array_column( $source->design->menus, 'slug' );
		// Import generates this menu from the documentation, so source can point at it without listing it.
		if ( array() !== $source->docs->sections ) {
			$menus[] = DocsImporter::MENU_SLUG;
		}

		$known = array(
			'page'       => $paths[ ContentDocument::PAGE ],
			'post'       => $paths[ ContentDocument::POST ] ?? array(),
			'category'   => array_fill_keys( array_column( $source->categories, 'slug' ), true ),
			'tag'        => array_fill_keys( array_column( $source->tags, 'slug' ), true ),
			'pattern'    => array_fill_keys( array_column( $source->design->patterns, 'slug' ), true ),
			'navigation' => array_fill_keys( $menus, true ),
		);
		foreach ( $paths as $type => $type_paths ) {
			if ( ContentDocument::PAGE !== $type && ContentDocument::POST !== $type ) {
				$known[ EntityReferences::TYPE_PREFIX . $type ] = $type_paths;
			}
		}
		foreach ( $source->taxonomies as $taxonomy => $terms ) {
			$known[ EntityReferences::TERM_PREFIX . $taxonomy ] = array_fill_keys( array_column( $terms, 'slug' ), true );
		}

		return $known;
	}

	/**
	 * Checks that all block markup is supported and everything it points at exists.
	 *
	 * @param Source                             $source  Source model.
	 * @param string                             $content Block markup.
	 * @param string                             $file    Source path of the markup, named in diagnostics.
	 * @param array<string, array<string, true>> $known   Entities that references may name.
	 * @throws SourceException With code `unsupported_feature` or `missing_reference`.
	 */
	private function assert_markup( Source $source, string $content, string $file, array $known ): void {
		$this->assert_media( $source, $content, $file );
		$this->assert_references( $content, $file, $known );

		$problems = UnsupportedBlocks::find( $content );
		if ( array() !== $problems ) {
			throw SourceException::create( 'unsupported_feature', implode( ' ', $problems ), $file );
		}
	}

	/**
	 * Checks that references to other entities are portable and name an entity in source.
	 *
	 * @param string                             $content Block markup.
	 * @param string                             $file    Source path of the markup.
	 * @param array<string, array<string, true>> $known   Entities that references may name.
	 * @throws SourceException With code `unsupported_feature` for a database ID, or `missing_reference` for an unknown entity.
	 */
	private function assert_references( string $content, string $file, array $known ): void {
		foreach ( EntityReferences::find_ids( $content ) as $reference ) {
			throw SourceException::create(
				'unsupported_feature',
				sprintf(
					/* translators: 1: kind of item such as "page", 2: database ID, 3: kind again. */
					__( 'It refers to a %1$s by database ID %2$d. Source never contains database IDs; write the reference as "%3$s:<name>" instead.', 'staticberg' ),
					EntityReferences::name_of( $reference['kind'] ),
					$reference['id'],
					$reference['kind']
				),
				$file
			);
		}
		foreach ( EntityReferences::find_portable( $content ) as $reference ) {
			[ $kind, $key ] = explode( ':', $reference, 2 );
			if ( ! isset( $known[ $kind ][ $key ] ) ) {
				throw $this->missing( $file, sprintf( /* translators: %s: reference such as page:about. */ __( 'The reference "%s" does not name anything in this source.', 'staticberg' ), $reference ) );
			}
		}
	}

	/**
	 * Checks design records, the logo, and the site icon.
	 *
	 * @param Source                             $source Source model.
	 * @param array<string, array<string, true>> $known  Entities that references may name.
	 * @throws SourceException With code `missing_reference` or `unsupported_feature`.
	 */
	private function assert_design( Source $source, array $known ): void {
		foreach ( $source->design->markup() as $file => $markup ) {
			$this->assert_markup( $source, $markup, $file, $known );
		}
		if ( null !== $source->design->global_styles ) {
			// Global styles are JSON, so media and font references are quoted strings in its text.
			$styles = SourceJson::encode_native( $source->design->global_styles );
			$this->assert_media( $source, $styles, GlobalStylesDocument::PATH );
			$this->assert_fonts( $source, FontReferences::find_portable( $styles ), GlobalStylesDocument::PATH );
		}
		foreach ( $source->design->font_families as $family ) {
			foreach ( $family['faces'] as $face ) {
				$local = array_filter( (array) $face['src'], static fn( string $src ): bool => str_starts_with( $src, FontReferences::PREFIX ) );
				$this->assert_fonts( $source, $local, FontsDocument::PATH . ' (font "' . $family['slug'] . '")' );
			}
		}
		foreach ( SiteSettings::MEDIA_OPTIONS as $key => $option ) {
			if ( isset( $source->settings[ $key ] ) && ! isset( $source->media[ $source->settings[ $key ] ] ) ) {
				throw $this->missing( SiteSettingsDocument::PATH, sprintf( /* translators: 1: field name, 2: media path. */ __( 'The "%1$s" is the media file "%2$s", which does not exist.', 'staticberg' ), $key, $source->settings[ $key ] ) );
			}
		}
	}

	/**
	 * Checks that font files named by source exist.
	 *
	 * @param Source   $source Source model.
	 * @param string[] $paths  Portable font paths.
	 * @param string   $file   Source path of the referencing file, named in diagnostics.
	 * @throws SourceException With code `missing_reference` when a path is not a file under `public/design/fonts/`.
	 */
	private function assert_fonts( Source $source, array $paths, string $file ): void {
		foreach ( $paths as $path ) {
			if ( ! isset( $source->design->font_files[ $path ] ) ) {
				throw $this->missing( $file, sprintf( /* translators: %s: font path. */ __( 'The font file "%s" does not exist.', 'staticberg' ), $path ) );
			}
		}
	}

	/**
	 * Checks the portable media paths written anywhere in a text, whether block markup or JSON.
	 *
	 * @param Source $source Source model.
	 * @param string $text   Text containing portable media references.
	 * @param string $file   Source path of the text, named in diagnostics.
	 * @throws SourceException With code `missing_reference` when a referenced file is not in `public/media/`.
	 */
	private function assert_media( Source $source, string $text, string $file ): void {
		foreach ( MediaReferences::find_portable_ids( $text ) as $path ) {
			if ( ! isset( $source->media[ $path ] ) ) {
				throw $this->missing( $file, sprintf( /* translators: %s: media path. */ __( 'The media file "%s" does not exist.', 'staticberg' ), $path ) );
			}
		}
		foreach ( MediaReferences::find_portable_urls( $text ) as $path ) {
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
