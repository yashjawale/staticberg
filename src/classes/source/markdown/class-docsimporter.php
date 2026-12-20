<?php
/**
 * Creates WordPress pages from Markdown documents.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Runs in steps: pages first, then their content and the menu, because links between documents need the pages' addresses.
 */
final class DocsImporter {
	/**
	 * Folder below uploads that holds the documents' images, at their source paths.
	 *
	 * @var string
	 */
	public const UPLOAD_FOLDER = 'staticberg-docs';

	/**
	 * Slug of the generated navigation menu, which themes and customized templates can rely on.
	 *
	 * @var string
	 */
	public const MENU_SLUG = 'staticberg-docs';

	/**
	 * Page template that documentation pages use when the site has one with this slug.
	 *
	 * @var string
	 */
	public const TEMPLATE = 'documentation';

	/**
	 * Publish date of the menu. A Navigation block without a chosen menu shows the newest one, so an
	 * old date keeps any menu the site's owner made as the default.
	 *
	 * @var string
	 */
	private const MENU_DATE = '2000-01-01 00:00:00';

	/**
	 * Checks that no image would overwrite a file, before anything is imported.
	 *
	 * @param DocsSource $docs Validated documents.
	 * @throws SourceException With code `site_not_empty`.
	 */
	public function assert_allowed( DocsSource $docs ): void {
		foreach ( array_keys( $docs->images ) as $path ) {
			if ( file_exists( $this->image_target( $path ) ) ) {
				throw SourceException::create( 'site_not_empty', __( 'A file already exists at this upload path. Reset the site, including its uploads folder, and import again.', 'staticberg' ), $path );
			}
		}
	}

	/**
	 * Creates an empty page for every document.
	 *
	 * @param DocsSource $docs Validated documents, parents before children.
	 * @return array<string, int> Page IDs by page path.
	 * @throws SourceException With code `import_failed` when WordPress rejects a page or changes its slug.
	 */
	public function create_pages( DocsSource $docs ): array {
		$ids = array();
		// Includes templates declared by the theme and customized ones from source, which are imported before this.
		$template = isset( wp_get_theme()->get_page_templates( null, 'page' )[ self::TEMPLATE ] ) ? self::TEMPLATE : '';
		foreach ( $docs->documents as $file => $document ) {
			$parent    = dirname( $document->path );
			$arguments = array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => basename( $document->path ),
				'post_title'  => $document->title,
				'post_parent' => '.' === $parent ? 0 : $ids[ $parent ],
				'menu_order'  => (int) $document->order,
				'meta_input'  => array( GeneratedPages::META => $file ),
			);
			if ( '' !== $template ) {
				$arguments['page_template'] = $template;
			}
			// wp_insert_post() unslashes its input.
			$post_id = wp_insert_post( wp_slash( $arguments ), true );
			if ( is_wp_error( $post_id ) ) {
				throw SourceException::from_wp_error( $post_id, $file );
			}
			// Links are written for the path the file implies, so a slug WordPress changed would break them.
			if ( rawurldecode( get_post( $post_id )->post_name ) !== basename( $document->path ) ) {
				throw SourceException::create( 'import_failed', sprintf( /* translators: %s: slug WordPress chose. */ __( 'WordPress cannot use this filename as a slug; it would become "%s". Rename the file.', 'staticberg' ), rawurldecode( get_post( $post_id )->post_name ) ), $file );
			}
			$ids[ $document->path ] = $post_id;
		}

		return $ids;
	}

	/**
	 * Copies the images and writes each page's content, with links pointing at this site's addresses.
	 *
	 * Call this after the front page is set, because a document chosen as the front page has the site's address.
	 *
	 * @param DocsSource         $docs     Validated documents.
	 * @param array<string, int> $page_ids IDs from {@see self::create_pages()}.
	 * @throws SourceException With code `io_error` or `import_failed`.
	 */
	public function write_content( DocsSource $docs, array $page_ids ): void {
		foreach ( $docs->images as $path => $file ) {
			SourceFilesystem::copy_file( $file, $this->image_target( $path ) );
		}

		$links        = new MarkdownLinks( $docs->documents, $docs->images );
		$renderer     = new MarkdownRenderer();
		$uploads      = wp_get_upload_dir()['baseurl'] . '/' . self::UPLOAD_FOLDER . '/';
		$no_revisions = static fn(): int => 0;
		add_filter( 'wp_revisions_to_keep', $no_revisions );
		try {
			foreach ( $docs->documents as $file => $document ) {
				$content = $renderer->render(
					$document,
					$document->title,
					static function ( string $target, bool $is_image ) use ( $links, $file, $docs, $page_ids, $uploads ): string {
						$resolved = $links->resolve( $target, $is_image, $file );

						return match ( $resolved['type'] ) {
							MarkdownLinks::DOCUMENT => get_permalink( $page_ids[ $docs->documents[ $resolved['value'] ]->path ] ) . $resolved['suffix'],
							MarkdownLinks::IMAGE    => $uploads . implode( '/', array_map( 'rawurlencode', explode( '/', $resolved['value'] ) ) ) . $resolved['suffix'],
							MarkdownLinks::SITE     => home_url( $resolved['value'] ) . $resolved['suffix'],
							default                 => $resolved['value'],
						};
					}
				);
				$result  = wp_update_post(
					wp_slash(
						array(
							'ID'           => $page_ids[ $document->path ],
							'post_content' => $content,
						)
					),
					true
				);
				if ( is_wp_error( $result ) ) {
					throw SourceException::from_wp_error( $result, $file );
				}
			}
		} finally {
			remove_filter( 'wp_revisions_to_keep', $no_revisions );
		}
	}

	/**
	 * Creates the navigation menu holding the documentation tree.
	 *
	 * Call this after the front page is set, like {@see self::write_content()}.
	 *
	 * @param DocsSource         $docs     Validated documents.
	 * @param array<string, int> $page_ids IDs from {@see self::create_pages()}.
	 * @return int Menu ID, or zero when there are no documents.
	 * @throws SourceException With code `import_failed` when WordPress rejects the menu.
	 */
	public function create_menu( DocsSource $docs, array $page_ids ): int {
		if ( array() === $docs->documents ) {
			return 0;
		}

		$menu_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'     => 'wp_navigation',
					'post_status'   => 'publish',
					'post_name'     => self::MENU_SLUG,
					'post_title'    => __( 'Documentation', 'staticberg' ),
					'post_content'  => $this->menu_blocks( $docs->menu(), $page_ids ),
					'post_date'     => self::MENU_DATE,
					'post_date_gmt' => self::MENU_DATE,
					'meta_input'    => array( GeneratedPages::META => SiteSettingsDocument::PATH ),
				)
			),
			true
		);
		if ( is_wp_error( $menu_id ) ) {
			throw SourceException::from_wp_error( $menu_id, SiteSettingsDocument::PATH );
		}

		return $menu_id;
	}

	/**
	 * Writes menu entries as Navigation blocks: a submenu for a page with visible pages below it, else a link.
	 *
	 * @param list<array{document: MarkdownDocument, children: list<mixed>}> $items    Entries from {@see DocsSource::menu()}.
	 * @param array<string, int>                                             $page_ids Page IDs by page path.
	 * @return string Block markup.
	 */
	private function menu_blocks( array $items, array $page_ids ): string {
		$blocks = '';
		foreach ( $items as $item ) {
			$page_id    = $page_ids[ $item['document']->path ];
			$attributes = array(
				// The block prints its label as HTML.
				'label' => esc_html( $item['document']->label() ),
				'type'  => 'page',
				'id'    => $page_id,
				'url'   => get_permalink( $page_id ),
				'kind'  => 'post-type',
			);
			$blocks    .= array() === $item['children']
				? get_comment_delimited_block_content( 'core/navigation-link', $attributes, '' )
				: get_comment_delimited_block_content( 'core/navigation-submenu', $attributes, $this->menu_blocks( $item['children'], $page_ids ) );
		}

		return $blocks;
	}

	/**
	 * Gets where an image is copied to.
	 *
	 * @param string $path Source path of the image.
	 * @return string Absolute path below uploads.
	 */
	private function image_target( string $path ): string {
		return wp_get_upload_dir()['basedir'] . '/' . self::UPLOAD_FOLDER . '/' . $path;
	}
}
