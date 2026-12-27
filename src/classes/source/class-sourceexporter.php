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
 * Writes published posts and pages, taxonomies, referenced media, core settings, design customizations, and the theme declaration to a new directory or ZIP.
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
	 * @return array{posts: int, pages: int, categories: int, tags: int, media: int, templates: int, parts: int, patterns: int, menus: int, fonts: int, warnings: string[]} Counts and non-fatal warnings.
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
	 * @return array{posts: int, pages: int, categories: int, tags: int, media: int, templates: int, parts: int, patterns: int, menus: int, fonts: int, warnings: string[]} Counts and warnings.
	 * @throws SourceException When something cannot be represented, or a page sits inside a documentation section.
	 */
	private function write_snapshot( SourceWriter $writer, ThemeDeclaration $theme, string $address ): array {
		$uploads = wp_get_upload_dir();
		$media   = new ExportedMedia( $uploads['basedir'], $uploads['baseurl'] );
		$fonts   = wp_get_font_dir();
		$pages   = $this->published( 'page' );
		$posts   = $this->published( 'post' );

		$page_paths = $this->page_paths( $pages );
		// Documentation pages are not exported, but markup and the homepage setting may name them like pages.
		$linkable   = $page_paths + $this->page_paths( $this->published( DocsPostType::NAME ) );
		$post_slugs = array();
		foreach ( $posts as $post ) {
			$post_slugs[ $post->ID ] = rawurldecode( $post->post_name );
		}
		// Every kind of entity that markup can point at, so database IDs in markup become portable references.
		$content = new ContentExporter(
			$media,
			array(
				'page'     => $linkable,
				'post'     => $post_slugs,
				'category' => $this->term_slugs_by_id( 'category' ),
				'tag'      => $this->term_slugs_by_id( 'post_tag' ),
			) + DesignExporter::reference_maps(),
			$uploads['baseurl'],
			home_url()
		);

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
		// After content, because a navigation menu WordPress made by itself is exported only when content uses it.
		$design = ( new DesignExporter( $content, $media, new ExportedFonts( $fonts['basedir'], $fonts['baseurl'] ) ) )->write( $writer );

		$categories = $this->terms( 'category' );
		$tags       = $this->terms( 'post_tag' );
		$writer->write( TaxonomiesDocument::PATH, TaxonomiesDocument::serialize( $categories, $tags ) );

		$settings       = ( new SiteSettings() )->read( $linkable, $media );
		$media_metadata = MediaDocument::serialize( $media->write( $writer ) );
		if ( '' !== $media_metadata ) {
			$writer->write( MediaDocument::PATH, $media_metadata );
		}
		$writer->write( SiteSettingsDocument::PATH, SiteSettingsDocument::serialize( $settings, $theme, $sections, $address, SiteSearch::is_enabled() ) );
		// Remote themes are only referenced; a local theme has no other copy, so its files travel with the source.
		if ( ThemeDeclaration::LOCAL === $theme->source ) {
			$files = ThemeFiles::list( wp_get_theme()->get_stylesheet_directory() );
			ThemeFiles::assert_block_theme( $files, 'themes/' . $theme->slug );
			foreach ( $files as $relative => $absolute ) {
				$writer->copy( 'themes/' . $theme->slug . '/' . $relative, $absolute );
			}
		}

		return array(
			'posts'      => count( $posts ),
			'pages'      => count( $pages ),
			'categories' => count( $categories ),
			'tags'       => count( $tags ),
			'media'      => count( $media->paths_by_id() ),
			'templates'  => $design['templates'],
			'parts'      => $design['parts'],
			'patterns'   => $design['patterns'],
			'menus'      => $design['menus'],
			'fonts'      => $design['fonts'],
			'warnings'   => array_merge( $this->warnings(), $design['warnings'], $this->docs_warnings( $owned ) ),
		);
	}

	/**
	 * Fetches the published content that is safe to put in public source.
	 *
	 * Drafts, private, scheduled, trashed, and password-protected items are never included.
	 *
	 * @param string $post_type `post`, `page`, or the documentation post type.
	 * @return \WP_Post[] Posts in ID order.
	 */
	private function published( string $post_type ): array {
		return get_posts(
			array(
				'post_type'    => $post_type,
				'post_status'  => 'publish',
				'has_password' => false,
				'numberposts'  => -1,
				'orderby'      => 'ID',
				'order'        => 'ASC',
			)
		);
	}

	/**
	 * Computes each page's source path from its ancestors' slugs.
	 *
	 * @param \WP_Post[] $pages Published pages.
	 * @return array<int, string> Path such as `docs/install`, by page ID.
	 * @throws SourceException With code `missing_reference` when a page's parent is not exported.
	 */
	private function page_paths( array $pages ): array {
		$by_id = array();
		foreach ( $pages as $page ) {
			$by_id[ $page->ID ] = $page;
		}

		$paths = array();
		foreach ( $pages as $page ) {
			$segments = array();
			for ( $cursor = $page; null !== $cursor; $cursor = $by_id[ $cursor->post_parent ] ?? null ) {
				$segments[] = rawurldecode( $cursor->post_name );
				if ( 0 === $cursor->post_parent ) {
					break;
				}
				if ( ! isset( $by_id[ $cursor->post_parent ] ) ) {
					throw SourceException::create(
						'missing_reference',
						sprintf(
							/* translators: %s: page title. */
							__( 'The page "%s" has a parent that is not published (or is password protected), so its place in the hierarchy cannot be exported. Publish the parent or remove the page.', 'staticberg' ),
							$page->post_title
						),
						ContentDocument::file_path_for( ContentDocument::PAGE, rawurldecode( $page->post_name ) )
					);
				}
			}
			$paths[ $page->ID ] = implode( '/', array_reverse( $segments ) );
		}

		return $paths;
	}

	/**
	 * Converts one post or page and writes it.
	 *
	 * @param SourceWriter    $writer  Snapshot writer.
	 * @param ExportedMedia   $media   Collector of referenced media.
	 * @param ContentExporter $content Converter of block markup.
	 * @param \WP_Post        $post    Post or page to export.
	 * @param string          $type    Either {@see ContentDocument::POST} or {@see ContentDocument::PAGE}.
	 * @param string          $path    Slug or page path.
	 * @throws SourceException When the content cannot be represented or a reference is broken.
	 */
	private function write_document( SourceWriter $writer, ExportedMedia $media, ContentExporter $content, \WP_Post $post, string $type, string $path ): void {
		$file   = ContentDocument::file_path_for( $type, $path );
		$markup = $content->to_portable( $post->post_content, $file );

		$thumbnail_id = (int) get_post_thumbnail_id( $post );
		$gmt          = '0000-00-00 00:00:00' === $post->post_date_gmt ? get_gmt_from_date( $post->post_date ) : $post->post_date_gmt;
		$document     = new ContentDocument(
			$type,
			$path,
			$post->post_title,
			( new \DateTimeImmutable( $gmt, new \DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d\TH:i:s\Z' ),
			$post->post_excerpt,
			ContentDocument::POST === $type ? $this->term_slugs( $post->ID, 'category' ) : array(),
			ContentDocument::POST === $type ? $this->term_slugs( $post->ID, 'post_tag' ) : array(),
			(string) get_page_template_slug( $post ),
			0 < $thumbnail_id ? $media->register_id( $thumbnail_id, $file ) : '',
			(int) $post->menu_order,
			$markup,
			ContentDocument::POST === $type && is_sticky( $post->ID ),
			ContentDocument::POST === $type ? (string) get_post_format( $post ) : ''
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
	 * @param string $taxonomy Either `category` or `post_tag`.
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
	 * @param string $taxonomy Either `category` or `post_tag`.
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
	 * @return string[] Plain-text warnings.
	 */
	private function warnings(): array {
		$warnings = array();
		foreach ( get_post_types(
			array(
				'public'   => true,
				'_builtin' => false,
			),
			'objects'
		) as $post_type ) {
			// Its pages are rebuilt from the Markdown, which {@see self::docs_warnings()} reports.
			if ( DocsPostType::NAME === $post_type->name ) {
				continue;
			}
			$count = (int) wp_count_posts( $post_type->name )->publish;
			if ( $count > 0 ) {
				$warnings[] = sprintf(
					/* translators: 1: number of items, 2: post type name. */
					_n( '%1$d published "%2$s" item is not exported because custom post types are not supported.', '%1$d published "%2$s" items are not exported because custom post types are not supported.', $count, 'staticberg' ),
					$count,
					$post_type->name
				);
			}
		}

		$warnings = array_merge( $warnings, DesignExporter::inactive_theme_records() );

		$other_plugins = array_diff( (array) get_option( 'active_plugins', array() ), array( plugin_basename( dirname( __DIR__, 3 ) . '/staticberg.php' ) ) );
		if ( array() !== $other_plugins ) {
			$warnings[] = sprintf(
				/* translators: %d: number of plugins. */
				_n( '%d other plugin is active. Plugins are not part of source, so content that depends on it may not rebuild the same way.', '%d other plugins are active. Plugins are not part of source, so content that depends on them may not rebuild the same way.', count( $other_plugins ), 'staticberg' ),
				count( $other_plugins )
			);
		}

		return $warnings;
	}
}
