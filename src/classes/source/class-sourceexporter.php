<?php
/**
 * Exports the current site as a portable source snapshot.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

use Staticberg\Build\BuildStore;
use Staticberg\Build\SiteSearch;
use Staticberg\Build\UrlParser;

/**
 * Writes published posts, pages, and custom post type items, taxonomies, referenced media, core settings, design customizations, and the theme and plugin declarations to a new directory or ZIP.
 *
 * The snapshot is built in a private staging directory next to the destination and moved into place
 * only when complete, so a failed export never leaves a partial result.
 */
final class SourceExporter {
	/**
	 * Exports the site.
	 *
	 * @param string                     $destination   New directory path, or a new path ending in `.zip` for an archive.
	 * @param array<string, string>|null $theme_request Theme source the user supplies, see {@see SiteTheme::declare()}; null uses the active theme's record, or assumes WordPress.org.
	 * @param string                     $address       Public address the site is published at, written to the source instead of the saved one; empty uses the saved address.
	 * @return array{posts: int, pages: int, items: int, categories: int, tags: int, terms: int, media: int, templates: int, parts: int, patterns: int, menus: int, fonts: int, warnings: string[]} Counts and non-fatal warnings.
	 * @throws SourceException With code `destination_required` or `invalid_destination` when there is no usable address; otherwise when the site has content source cannot preserve, a reference is broken, two entities collide, or writing fails.
	 */
	public function export( string $destination, ?array $theme_request = null, string $address = '' ): array {
		// Chosen first, so that a site without one fails before anything is written.
		$address = $this->choose_address( $address );
		$theme   = new SiteTheme();
		// An assumed source is reported and not remembered, so it keeps following the active theme.
		$assumed     = null === $theme_request && ! $theme->has_saved();
		$declaration = $theme->declare( $theme_request );

		$parent = realpath( dirname( $destination ) );
		if ( false === $parent || ! is_dir( $parent ) || file_exists( $destination ) || is_link( $destination ) ) {
			throw SourceException::create( 'io_error', __( 'The destination must be a new path inside an existing directory.', 'staticberg' ), $destination );
		}
		$destination = $parent . '/' . basename( $destination );
		$staging     = $parent . '/.staticberg-export-' . bin2hex( random_bytes( 8 ) );

		try {
			SourceFilesystem::make_directory( $staging );
			$summary = $this->write_snapshot( new SourceWriter( $staging ), $declaration, $address );

			if ( str_ends_with( strtolower( $destination ), '.zip' ) ) {
				SourceArchive::create( $staging, $staging . '.zip' );
				SourceFilesystem::rename( $staging . '.zip', $destination );
			} else {
				SourceFilesystem::rename( $staging, $destination );
			}
			// Saved only once the snapshot exists, so a failed export never changes what the next one declares.
			if ( ! $assumed ) {
				$theme->save( $declaration );
			}
		} finally {
			// After a successful directory export the staging path no longer exists, so this only cleans up failures and ZIP staging.
			SourceFilesystem::remove_tree( $staging );
			SourceFilesystem::remove_tree( $staging . '.zip' );
		}

		if ( $assumed ) {
			$summary['warnings'][] = sprintf(
				/* translators: 1: theme slug, 2: theme version. */
				__( 'No theme source was given, so "%1$s" %2$s was recorded as a WordPress.org theme. If it did not come from there, a rebuild will fail or use different code; export again with --theme-source.', 'staticberg' ),
				$declaration->slug,
				$declaration->version
			);
		}

		return $summary;
	}

	/**
	 * Chooses the address the source records as where the site is published.
	 *
	 * Every source states it, so that a build from the source, in CI or anywhere else, needs no other setting and
	 * pull requests from forks build for the same address. The address saved in Staticberg's settings is used unless
	 * one is given.
	 *
	 * @param string $given Address passed to the export, or an empty string.
	 * @return string A usable address.
	 * @throws SourceException With code `destination_required` when there is none, or `invalid_destination` when it cannot be a site's public URL.
	 */
	private function choose_address( string $given ): string {
		$given   = trim( $given );
		$address = '' !== $given ? $given : BuildStore::get_instance()->destination_url();
		if ( '' === $address ) {
			throw SourceException::create( 'destination_required', __( 'Save the website address under Settings first, or pass one with --destination. The source records where the site is published, and a build needs it.', 'staticberg' ), SiteSettingsDocument::PATH );
		}
		if ( ! UrlParser::is_destination( $address ) ) {
			throw SourceException::create( 'invalid_destination', __( 'The address must be an http or https address without spaces, a user name, a password, "?", or "#", such as "https://owner.github.io/project/".', 'staticberg' ), SiteSettingsDocument::PATH );
		}

		return $address;
	}

	/**
	 * Builds every file of the snapshot.
	 *
	 * @param SourceWriter     $writer  Writer for the staging directory.
	 * @param ThemeDeclaration $theme   Theme declaration to record.
	 * @param string           $address Public address the site is published at.
	 * @return array{posts: int, pages: int, items: int, categories: int, tags: int, terms: int, media: int, templates: int, parts: int, patterns: int, menus: int, fonts: int, warnings: string[]} Counts and warnings.
	 * @throws SourceException When something cannot be represented, or a page sits inside a documentation section.
	 */
	private function write_snapshot( SourceWriter $writer, ThemeDeclaration $theme, string $address ): array {
		$uploads = wp_get_upload_dir();
		$media   = new ExportedMedia( $uploads['basedir'], $uploads['baseurl'] );
		$fonts   = wp_get_font_dir();
		$pages   = $this->published( 'page' );
		$posts   = $this->published( 'post' );

		$page_paths = $this->paths( $pages, ContentDocument::PAGE );
		// Documentation pages are not exported, but markup and the homepage setting may name them like pages.
		$linkable   = $page_paths + $this->paths( $this->published( DocsPostType::NAME ), ContentDocument::PAGE );
		$post_slugs = $this->paths( $posts, ContentDocument::POST );
		$items      = array();
		$item_paths = array();
		foreach ( ContentTypes::post_types() as $type ) {
			$items[ $type ]      = $this->published( $type );
			$item_paths[ $type ] = $this->paths( $items[ $type ], $type );
		}
		$taxonomies = ContentTypes::taxonomies();

		// Every kind of entity that markup can point at, so database IDs in markup become portable references.
		$maps = array(
			'page'     => $linkable,
			'post'     => $post_slugs,
			'category' => $this->term_slugs_by_id( 'category' ),
			'tag'      => $this->term_slugs_by_id( 'post_tag' ),
		) + DesignExporter::reference_maps();
		foreach ( $item_paths as $type => $paths ) {
			$maps[ EntityReferences::TYPE_PREFIX . $type ] = $paths;
		}
		foreach ( $taxonomies as $taxonomy ) {
			$maps[ EntityReferences::TERM_PREFIX . $taxonomy ] = $this->term_slugs_by_id( $taxonomy );
		}
		$content = new ContentExporter( $media, $maps, $uploads['baseurl'], home_url() );

		$sections = GeneratedPages::get_instance()->sections();
		$owned    = array_column( $sections, 'directory' );
		foreach ( $pages as $page ) {
			// Import would refuse such a page, so fail now rather than write an unusable source.
			if ( in_array( explode( '/', $page_paths[ $page->ID ] )[0], $owned, true ) ) {
				throw SourceException::create( 'path_collision', __( 'This page is inside a Markdown documentation section. Move it elsewhere, or write it as a Markdown file in the repository.', 'staticberg' ), ContentDocument::file_path_for( ContentDocument::PAGE, $page_paths[ $page->ID ] ) );
			}
			$this->write_document( $writer, $media, $content, $page, ContentDocument::PAGE, $page_paths[ $page->ID ] );
		}
		foreach ( $posts as $post ) {
			$this->write_document( $writer, $media, $content, $post, ContentDocument::POST, $post_slugs[ $post->ID ] );
		}
		foreach ( $items as $type => $type_items ) {
			foreach ( $type_items as $item ) {
				$this->write_document( $writer, $media, $content, $item, $type, $item_paths[ $type ][ $item->ID ] );
			}
		}
		// After content, because a navigation menu WordPress made by itself is exported only when content uses it.
		$design = ( new DesignExporter( $content, $media, new ExportedFonts( $fonts['basedir'], $fonts['baseurl'] ) ) )->write( $writer );

		$categories = $this->terms( 'category' );
		$tags       = $this->terms( 'post_tag' );
		$custom     = array();
		foreach ( $taxonomies as $taxonomy ) {
			$custom[ $taxonomy ] = $this->terms( $taxonomy );
		}
		$writer->write( TaxonomiesDocument::PATH, TaxonomiesDocument::serialize( $categories, $tags, $custom ) );

		$settings       = ( new SiteSettings() )->read( $linkable, $media );
		$media_metadata = MediaDocument::serialize( $media->write( $writer ) );
		if ( '' !== $media_metadata ) {
			$writer->write( MediaDocument::PATH, $media_metadata );
		}
		$plugins = ( new SitePlugins() )->describe();
		$writer->write( SiteSettingsDocument::PATH, SiteSettingsDocument::serialize( $settings, $theme, $sections, $address, SiteSearch::is_enabled(), array_values( array_filter( array_column( $plugins, 'declaration' ) ) ) ) );
		// Remote themes are only referenced; a local theme has no other copy, so its files travel with the source.
		if ( ThemeDeclaration::LOCAL === $theme->source ) {
			$files = PackageFiles::list( wp_get_theme()->get_stylesheet_directory() );
			PackageFiles::assert_block_theme( $files, 'themes/' . $theme->slug );
			foreach ( $files as $relative => $absolute ) {
				$writer->copy( 'themes/' . $theme->slug . '/' . $relative, $absolute );
			}
		}

		return array(
			'posts'      => count( $posts ),
			'pages'      => count( $pages ),
			'items'      => array_sum( array_map( 'count', $items ) ),
			'categories' => count( $categories ),
			'tags'       => count( $tags ),
			'terms'      => array_sum( array_map( 'count', $custom ) ),
			'media'      => count( $media->paths_by_id() ),
			'templates'  => $design['templates'],
			'parts'      => $design['parts'],
			'patterns'   => $design['patterns'],
			'menus'      => $design['menus'],
			'fonts'      => $design['fonts'],
			'warnings'   => array_merge(
				$this->warnings( $items ),
				$this->field_warnings(
					array(
						'post' => $posts,
						'page' => $pages,
					) + $items
				),
				$design['warnings'],
				array_values( array_filter( array_column( $plugins, 'warning' ) ) ),
				$this->docs_warnings( $owned )
			),
		);
	}

	/**
	 * Fetches the published content that is safe to put in public source.
	 *
	 * Drafts, private, scheduled, trashed, and password-protected items are never included.
	 *
	 * @param string $post_type Post type name.
	 * @return \WP_Post[] Posts in ID order.
	 */
	private function published( string $post_type ): array {
		return PublishedPosts::find( $post_type, array( 'has_password' => false ) );
	}

	/**
	 * Computes each record's source path: its slug, after its ancestors' slugs when its type is hierarchical.
	 *
	 * @param \WP_Post[] $posts Published records of one type.
	 * @param string     $type  Post type the paths are for.
	 * @return array<int, string> Path such as `docs/install`, by post ID.
	 * @throws SourceException With code `missing_reference` when a record's parent is not exported.
	 */
	private function paths( array $posts, string $type ): array {
		// Posts are not hierarchical, so their parent, if a plugin set one, is not part of their path.
		$nested = ContentDocument::PAGE === $type || is_post_type_hierarchical( $type );
		$by_id  = array();
		foreach ( $posts as $post ) {
			$by_id[ $post->ID ] = $post;
		}

		$paths = array();
		foreach ( $posts as $post ) {
			$segments = array();
			for ( $cursor = $post; null !== $cursor; $cursor = $by_id[ $cursor->post_parent ] ?? null ) {
				$segments[] = rawurldecode( $cursor->post_name );
				if ( ! $nested || 0 === $cursor->post_parent ) {
					break;
				}
				if ( ! isset( $by_id[ $cursor->post_parent ] ) ) {
					throw SourceException::create(
						'missing_reference',
						sprintf(
							/* translators: %s: title of a page or other item. */
							__( '"%s" has a parent that is not published (or is password protected), so its place in the hierarchy cannot be exported. Publish the parent or remove this item.', 'staticberg' ),
							$post->post_title
						),
						ContentDocument::file_path_for( $type, rawurldecode( $post->post_name ) )
					);
				}
			}
			$paths[ $post->ID ] = implode( '/', array_reverse( $segments ) );
		}

		return $paths;
	}

	/**
	 * Converts one post, page, or custom post type item and writes it.
	 *
	 * @param SourceWriter    $writer  Snapshot writer.
	 * @param ExportedMedia   $media   Collector of referenced media.
	 * @param ContentExporter $content Converter of block markup.
	 * @param \WP_Post        $post    Record to export.
	 * @param string          $type    Its post type.
	 * @param string          $path    Slug or path.
	 * @throws SourceException When the content cannot be represented or a reference is broken.
	 */
	private function write_document( SourceWriter $writer, ExportedMedia $media, ContentExporter $content, \WP_Post $post, string $type, string $path ): void {
		$file   = ContentDocument::file_path_for( $type, $path );
		$markup = $content->to_portable( $post->post_content, $file );

		$thumbnail_id = (int) get_post_thumbnail_id( $post );
		$gmt          = '0000-00-00 00:00:00' === $post->post_date_gmt ? get_gmt_from_date( $post->post_date ) : $post->post_date_gmt;
		$terms        = array();
		foreach ( ContentTypes::taxonomies() as $taxonomy ) {
			$slugs = is_object_in_taxonomy( $type, $taxonomy ) ? $this->term_slugs( $post->ID, $taxonomy ) : array();
			if ( array() !== $slugs ) {
				$terms[ $taxonomy ] = $slugs;
			}
		}
		ksort( $terms, SORT_STRING );
		// A custom type has categories and tags only when it is registered with them.
		$has      = static fn( string $taxonomy ): bool => ContentDocument::POST === $type || ( ContentDocument::PAGE !== $type && is_object_in_taxonomy( $type, $taxonomy ) );
		$document = new ContentDocument(
			$type,
			$path,
			$post->post_title,
			( new \DateTimeImmutable( $gmt, new \DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d\TH:i:s\Z' ),
			$post->post_excerpt,
			$has( 'category' ) ? $this->term_slugs( $post->ID, 'category' ) : array(),
			$has( 'post_tag' ) ? $this->term_slugs( $post->ID, 'post_tag' ) : array(),
			(string) get_page_template_slug( $post ),
			0 < $thumbnail_id ? $media->register_id( $thumbnail_id, $file ) : '',
			(int) $post->menu_order,
			$markup,
			ContentDocument::POST === $type && is_sticky( $post->ID ),
			// False, so an empty string, for a type without post formats.
			ContentDocument::PAGE === $type ? '' : (string) get_post_format( $post ),
			$terms,
			array_map( static fn( mixed $value ): mixed => $content->value_to_portable( $value, $file ), CustomFields::read( $post->ID, $type ) )
		);

		$writer->write( $file, $document->serialize() );
	}

	/**
	 * Lists the term slugs assigned to a post.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $taxonomy Taxonomy name.
	 * @return string[] Decoded slugs sorted for stable output.
	 */
	private function term_slugs( int $post_id, string $taxonomy ): array {
		$slugs = array_map( 'rawurldecode', wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'slugs' ) ) );
		sort( $slugs, SORT_STRING );

		return $slugs;
	}

	/**
	 * Maps the IDs of a taxonomy's terms to their slugs, for references in markup.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return array<int, string> Decoded slug by term ID.
	 */
	private function term_slugs_by_id( string $taxonomy ): array {
		$slugs = array();
		foreach ( get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
			)
		) as $term ) {
			$slugs[ $term->term_id ] = rawurldecode( $term->slug );
		}

		return $slugs;
	}

	/**
	 * Lists every term of a taxonomy, including terms without posts.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return array<int, array<string, string>> Terms in {@see TaxonomiesDocument} shape.
	 */
	private function terms( string $taxonomy ): array {
		$terms    = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
			)
		);
		$slug_for = array();
		foreach ( $terms as $term ) {
			$slug_for[ $term->term_id ] = rawurldecode( $term->slug );
		}

		return array_map(
			static fn( \WP_Term $term ): array => array(
				'slug'        => $slug_for[ $term->term_id ],
				// WordPress HTML-escapes term names when saving, so decoding is the exact inverse. Descriptions keep their stored KSES form.
				'name'        => wp_specialchars_decode( $term->name, ENT_QUOTES ),
				'description' => $term->description,
				'parent'      => $slug_for[ $term->parent ] ?? '',
			),
			$terms
		);
	}

	/**
	 * Reminds the user that the snapshot alone does not hold the documentation.
	 *
	 * @param string[] $folders Section folders.
	 * @return string[] Plain-text warning, or nothing without documentation.
	 */
	private function docs_warnings( array $folders ): array {
		if ( array() === $folders ) {
			return array();
		}

		return array(
			sprintf(
				/* translators: %s: list of folder names. */
				__( 'Markdown documents and their images are not exported. Keep these folders from your repository with this snapshot: %s, and public/images if documents use it.', 'staticberg' ),
				implode( ', ', $folders )
			),
		);
	}

	/**
	 * Reports things that are not exported but do not make the export unfaithful by themselves.
	 *
	 * @param array<string, \WP_Post[]> $items Exported custom post type items, by post type.
	 * @return string[] Plain-text warnings.
	 */
	private function warnings( array $items ): array {
		$warnings = array();
		foreach ( get_post_types(
			array(
				'public'   => true,
				'_builtin' => false,
			)
		) as $type ) {
			// Documentation pages are rebuilt from the Markdown, which {@see self::docs_warnings()} reports.
			if ( isset( $items[ $type ] ) || DocsPostType::NAME === $type ) {
				continue;
			}
			$count = (int) wp_count_posts( $type )->publish;
			if ( $count > 0 ) {
				$warnings[] = sprintf(
					/* translators: 1: number of items, 2: post type name. */
					_n( '%1$d published "%2$s" item has no public page, so it is not part of the source.', '%1$d published "%2$s" items have no public pages, so they are not part of the source.', $count, 'staticberg' ),
					$count,
					$type
				);
			}
		}

		return array_merge( $warnings, DesignExporter::inactive_theme_records() );
	}

	/**
	 * Reports custom fields that are left out, and carried ones that may not survive a rebuild.
	 *
	 * Hidden fields are bookkeeping of WordPress and plugins, as is the `enclosure` WordPress adds for linked media.
	 *
	 * @param array<string, \WP_Post[]> $records Exported records, by post type.
	 * @return string[] Plain-text warnings.
	 */
	private function field_warnings( array $records ): array {
		$warnings = array();
		$numbers  = array();
		foreach ( $records as $type => $posts ) {
			$left   = array();
			$fields = CustomFields::registered( (string) $type );
			foreach ( $posts as $post ) {
				$carried = CustomFields::read( $post->ID, (string) $type );
				foreach ( (array) get_post_custom_keys( $post->ID ) as $key ) {
					$key = (string) $key;
					if ( ! isset( $carried[ $key ] ) && 'enclosure' !== $key && ! is_protected_meta( $key, 'post' ) ) {
						$left[ $key ] = $key;
					}
				}
				foreach ( $carried as $key => $value ) {
					if ( $fields[ $key ]['numbers'] && array() !== array_filter( (array) $value ) ) {
						$numbers[ $key ] = $key;
					}
				}
			}
			if ( array() !== $left ) {
				ksort( $left, SORT_STRING );
				$warnings[] = sprintf(
					/* translators: 1: post type name, 2: list of custom field names. */
					__( 'Some "%1$s" items have custom fields that are not part of the source, so a site rebuilt from it will not have them: %2$s. A field is carried when a plugin or theme registers it with "show_in_rest".', 'staticberg' ),
					$type,
					implode( ', ', $left )
				);
			}
		}
		if ( array() !== $numbers ) {
			ksort( $numbers, SORT_STRING );
			$warnings[] = sprintf(
				/* translators: %s: list of custom field names. */
				__( 'These custom fields hold whole numbers, which are copied as they are: %s. Any that are IDs of posts, media, or terms will point at the wrong items on a rebuilt site.', 'staticberg' ),
				implode( ', ', $numbers )
			);
		}

		return $warnings;
	}
}
