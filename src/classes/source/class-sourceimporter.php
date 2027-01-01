<?php
/**
 * Imports a portable source into an empty site.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

use Staticberg\Build\BuildStore;
use Staticberg\Build\SiteSearch;

/**
 * Reads and validates a source directory or ZIP, then creates its records in an empty site.
 *
 * Everything that can be checked is checked before the site changes. There is deliberately no
 * rollback: if WordPress rejects a record midway, reset the site and import again.
 */
final class SourceImporter {
	/**
	 * Whether the last import got as far as changing the site.
	 *
	 * @var bool
	 */
	private bool $changed_site = false;

	/**
	 * The saved website address that the last import replaced, or an empty string.
	 *
	 * @var string
	 */
	private string $replaced_destination = '';

	/**
	 * Creates an importer.
	 *
	 * @param \Closure|null $before_change Called once every check has passed, just before the site changes.
	 */
	public function __construct( private readonly ?\Closure $before_change = null ) {}

	/**
	 * Validates a source as import would, without changing the site.
	 *
	 * The theme and plugins need not be installed yet, and whether the site is empty is {@see ImportGuard}'s question.
	 *
	 * @param string $source_path Source directory, or a ZIP archive of one.
	 * @return array{title: string, theme: ThemeDeclaration, plugins: PluginDeclaration[], destination: string, replaces: string, counts: array{posts: int, pages: int, items: int, categories: int, tags: int, terms: int, media: int, templates: int, parts: int, patterns: int, menus: int, fonts: int, documents: int}} What import would create; `destination` is the address the source records, and `replaces` the saved address it would replace.
	 * @throws SourceException With a code describing the first problem.
	 */
	public function check( string $source_path ): array {
		return SourceArchive::with_directory(
			$source_path,
			function ( string $directory ): array {
				$source = $this->read( $directory );
				$types  = array_count_values( array_column( $source->documents, 'type' ) );

				return array(
					'title'       => (string) ( $source->settings['title'] ?? '' ),
					'theme'       => $source->theme,
					'plugins'     => $source->plugins,
					'destination' => $source->destination,
					'replaces'    => $this->replaced_address( $source ),
					'counts'      => array(
						'posts'      => $types['post'] ?? 0,
						'pages'      => $types['page'] ?? 0,
						'items'      => count( $source->documents ) - ( $types['post'] ?? 0 ) - ( $types['page'] ?? 0 ),
						'categories' => count( $source->categories ),
						'tags'       => count( $source->tags ),
						'terms'      => array_sum( array_map( 'count', $source->taxonomies ) ),
						'media'      => count( $source->media ),
						'templates'  => count( $source->design->templates ),
						'parts'      => count( $source->design->parts ),
						'patterns'   => count( $source->design->patterns ),
						'menus'      => count( $source->design->menus ),
						'fonts'      => count( $source->design->font_families ),
						'documents'  => count( $source->docs->documents ),
					),
				);
			}
		);
	}

	/**
	 * Gives the saved website address that the last import replaced.
	 *
	 * @return string The previous address, or an empty string when none was saved or the source's was the same.
	 */
	public function replaced_destination(): string {
		return $this->replaced_destination;
	}

	/**
	 * Finds the saved website address that importing a source would replace.
	 *
	 * A source that records none leaves the saved address alone, and the same address replaces nothing.
	 *
	 * @param Source $source Validated source.
	 * @return string The saved address that would be lost, or an empty string.
	 */
	private function replaced_address( Source $source ): string {
		$saved = BuildStore::get_instance()->destination_url();

		return '' !== $source->destination && $saved !== $source->destination ? $saved : '';
	}

	/**
	 * Tells whether a failed import left the site changed, so that it has to be reset.
	 *
	 * @return bool True once {@see self::import()} passed all its checks.
	 */
	public function has_changed_site(): bool {
		return $this->changed_site;
	}

	/**
	 * Imports a source.
	 *
	 * The declared theme and plugins must already be active; import never installs code.
	 *
	 * @param string $source_path           Source directory, or a ZIP archive of one.
	 * @param bool   $remove_sample_content Whether to delete WordPress's default sample content, which the caller has confirmed.
	 * @return array{posts: int, pages: int, items: int, categories: int, tags: int, terms: int, media: int, templates: int, parts: int, patterns: int, menus: int, fonts: int, documents: int} Counts of imported records.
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
	 * @return array{posts: int, pages: int, items: int, categories: int, tags: int, terms: int, media: int, templates: int, parts: int, patterns: int, menus: int, fonts: int, documents: int} Counts of imported records.
	 * @throws SourceException When validation or WordPress rejects the source.
	 */
	private function import_directory( string $directory, bool $remove_sample_content ): array {
		$source = $this->read( $directory );
		$media  = new MediaImporter();
		$fonts  = new FontImporter();
		$docs   = new DocsImporter();
		$theme  = new SiteTheme();
		$theme->assert_active( $source->theme, $source->theme_files );
		( new SitePlugins() )->assert_active( $source->plugins );
		// The declared code is active now, so a type that is still missing comes from something the source does not declare.
		( new ContentTypes() )->assert_registered( $source );
		( new CustomFields() )->assert_registered( $source );
		$guard = new ImportGuard();
		$guard->assert_allowed( $remove_sample_content );
		// Set before the first deletion, so that a request stopped during it still counts as having changed the site.
		$this->changed_site = true;
		if ( null !== $this->before_change ) {
			( $this->before_change )();
		}
		$guard->prepare( $remove_sample_content );

		$settings = new SiteSettings();
		$settings->apply_general( $source->settings );
		// Not a WordPress setting, but Staticberg's own: the dashboard builds for this address and the next export keeps it.
		if ( '' !== $source->destination ) {
			$this->replaced_destination = $this->replaced_address( $source );
			BuildStore::get_instance()->save_destination_url( $source->destination );
		}
		// The source decides, so importing one without search also turns it off.
		SiteSearch::set_enabled( $source->search );
		$media_ids = $media->import( $source->media, $source->settings['icon'] ?? '' );
		$settings->apply_media( $source->settings, $media_ids );
		$term_ids   = ( new TermImporter() )->import( $source->categories, $source->tags, $source->taxonomies );
		$font_count = $fonts->import( $source->design->font_files, $source->design->font_families );
		// Design comes before content because a page may use a custom template, which WordPress checks when the page is inserted.
		$design   = ( new DesignImporter( $media_ids ) )->import( $source->design );
		$imported = ( new DocumentImporter( $media_ids, $term_ids ) )->import( $source->documents );
		$doc_ids  = $docs->create_pages( $source->docs );
		$page_ids = ( $imported['page'] ?? array() ) + $doc_ids;
		$post_ids = $imported['post'] ?? array();
		$item_ids = array_diff_key( $imported, array_flip( array( 'page', 'post' ) ) );
		$settings->apply_homepage( $source->settings, $page_ids );
		$docs->write_content( $source->docs, $doc_ids );
		$menu_id = $docs->create_menu( $source->docs, $doc_ids );
		GeneratedPages::get_instance()->save_sections( $source->docs->sections );

		// Every entity exists now, so references between them (pages, patterns, menus, terms) can become database IDs.
		$references = $design['ids'];
		// Customized templates may point at the generated menu, which source does not list among its menus.
		if ( $menu_id > 0 ) {
			$references[ 'navigation:' . DocsImporter::MENU_SLUG ] = $menu_id;
		}
		$by_kind = array(
			'page'     => $page_ids,
			'post'     => $post_ids,
			'category' => $term_ids['category'],
			'tag'      => $term_ids['post_tag'],
		);
		$records = array_merge( array_values( $page_ids ), array_values( $post_ids ), $design['posts'] );
		foreach ( $item_ids as $type => $ids ) {
			$by_kind[ EntityReferences::TYPE_PREFIX . $type ] = $ids;
			$records = array_merge( $records, array_values( $ids ) );
		}
		foreach ( array_diff_key( $term_ids, array_flip( array( 'category', 'post_tag' ) ) ) as $taxonomy => $ids ) {
			$by_kind[ EntityReferences::TERM_PREFIX . $taxonomy ] = $ids;
		}
		foreach ( $by_kind as $kind => $by_key ) {
			foreach ( $by_key as $key => $id ) {
				$references[ $kind . ':' . $key ] = $id;
			}
		}
		( new ReferenceResolver( $references ) )->resolve( $records );
		// The next export of this site reuses the declaration, so the user does not have to supply it again.
		$theme->save( $source->theme );
		// Do not flush here: taxonomies were registered at `init` without rewrite support because the permalink
		// structure was still plain, so rules generated in this process would lack category and tag archives.
		// Clearing the stored rules makes the next web request regenerate them from a correct registration.
		delete_option( 'rewrite_rules' );

		return array(
			'posts'      => count( $post_ids ),
			'pages'      => count( $imported['page'] ?? array() ),
			'items'      => array_sum( array_map( 'count', $item_ids ) ),
			'categories' => count( $source->categories ),
			'tags'       => count( $source->tags ),
			'terms'      => array_sum( array_map( 'count', $source->taxonomies ) ),
			'media'      => count( $media_ids ),
			'templates'  => count( $source->design->templates ),
			'parts'      => count( $source->design->parts ),
			'patterns'   => count( $source->design->patterns ),
			'menus'      => count( $source->design->menus ),
			'fonts'      => $font_count,
			'documents'  => count( $doc_ids ),
		);
	}

	/**
	 * Reads a source and checks everything that does not depend on the active theme and plugins.
	 *
	 * @param string $directory Source directory.
	 * @return Source Validated source.
	 * @throws SourceException When the source or this site rules out importing it.
	 */
	private function read( string $directory ): Source {
		$source = ( new SourceReader() )->read( $directory );
		( new MediaImporter() )->assert_allowed( $source->media );
		( new FontImporter() )->assert_allowed( $source->design->font_files );
		( new DocsImporter() )->assert_allowed( $source->docs );

		return $source;
	}
}
