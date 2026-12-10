<?php
/**
 * Imports templates, template parts, global styles, patterns, and navigation menus.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Creates design records for the active theme through WordPress's post, term, and global styles APIs.
 *
 * Markup is stored with media resolved but references to other entities left portable, because
 * those entities may not exist yet. {@see ReferenceResolver} completes them afterwards.
 */
final class DesignImporter {
	/**
	 * Creates an importer.
	 *
	 * @param array<string, int> $media_ids Attachment IDs by portable media path.
	 */
	public function __construct( private readonly array $media_ids ) {}

	/**
	 * Imports the design.
	 *
	 * @param DesignSource $design Validated design records.
	 * @return array{ids: array<string, int>, posts: int[]} Database IDs of patterns and menus by reference such as `pattern:hero`, and the IDs of every record whose markup may still hold portable references.
	 * @throws SourceException With code `import_failed` when WordPress rejects or alters a record.
	 */
	public function import( DesignSource $design ): array {
		$ids   = array();
		$posts = array();

		$category_ids = $this->import_pattern_categories( $design->pattern_categories );
		foreach ( $design->patterns as $pattern ) {
			$file    = PatternsDocument::PATH . ' (pattern "' . $pattern['slug'] . '")';
			$post_id = $this->insert( 'wp_block', $pattern['slug'], $pattern['title'], $pattern['content'], $pattern['description'], $file );
			if ( 'unsynced' === $pattern['sync'] ) {
				update_post_meta( $post_id, 'wp_pattern_sync_status', 'unsynced' );
			}
			if ( array() !== $pattern['categories'] ) {
				// Integers are read as term IDs; strings would be read as names.
				wp_set_object_terms( $post_id, array_map( static fn( string $slug ): int => $category_ids[ $slug ], $pattern['categories'] ), 'wp_pattern_category' );
			}
			$ids[ 'pattern:' . $pattern['slug'] ] = $post_id;
			$posts[]                              = $post_id;
		}
		foreach ( $design->menus as $menu ) {
			$file    = NavigationDocument::PATH . ' (menu "' . $menu['slug'] . '")';
			$post_id = $this->insert( 'wp_navigation', $menu['slug'], $menu['title'], $menu['content'], '', $file );

			$ids[ 'navigation:' . $menu['slug'] ] = $post_id;
			$posts[]                              = $post_id;
		}

		foreach ( $design->templates as $slug => $template ) {
			$post_id = $this->insert( 'wp_template', (string) $slug, $template['title'], $template['content'], $template['description'], TemplatesDocument::file_path( TemplatesDocument::TEMPLATE, (string) $slug ) );
			wp_set_object_terms( $post_id, get_stylesheet(), 'wp_theme' );
			if ( $template['suggestion'] ) {
				update_post_meta( $post_id, 'is_wp_suggestion', true );
			}
			$posts[] = $post_id;
		}
		foreach ( $design->parts as $slug => $part ) {
			$post_id = $this->insert( 'wp_template_part', (string) $slug, $part['title'], $part['content'], $part['description'], TemplatesDocument::file_path( TemplatesDocument::PART, (string) $slug ) );
			wp_set_object_terms( $post_id, get_stylesheet(), 'wp_theme' );
			wp_set_object_terms( $post_id, '' === $part['area'] ? TemplatesDocument::UNCATEGORIZED : $part['area'], 'wp_template_part_area' );
			$posts[] = $post_id;
		}

		if ( null !== $design->global_styles ) {
			$this->import_global_styles( $design->global_styles );
		}

		return array(
			'ids'   => $ids,
			'posts' => $posts,
		);
	}

	/**
	 * Creates the pattern categories.
	 *
	 * @param array<int, array<string, string>> $categories Categories from source.
	 * @return array<string, int> Term IDs by slug.
	 * @throws SourceException With code `import_failed` when WordPress rejects a term.
	 */
	private function import_pattern_categories( array $categories ): array {
		$ids = array();
		foreach ( $categories as $category ) {
			$arguments = array(
				'slug'        => $category['slug'],
				'description' => $category['description'],
			);
			$existing  = get_term_by( 'slug', $category['slug'], 'wp_pattern_category' );
			// WordPress expects slashed input for term names and arguments.
			$result = $existing instanceof \WP_Term
				? wp_update_term( $existing->term_id, 'wp_pattern_category', wp_slash( $arguments + array( 'name' => $category['name'] ) ) )
				: wp_insert_term( wp_slash( $category['name'] ), 'wp_pattern_category', wp_slash( $arguments ) );
			if ( is_wp_error( $result ) ) {
				throw SourceException::from_wp_error( $result, PatternsDocument::PATH );
			}
			$ids[ $category['slug'] ] = (int) $result['term_id'];
		}

		return $ids;
	}

	/**
	 * Inserts one published design record and checks that WordPress kept its slug.
	 *
	 * @param string $post_type Post type.
	 * @param string $slug      Slug the record is identified by.
	 * @param string $title     Title.
	 * @param string $content   Block markup, with media still portable.
	 * @param string $excerpt   Description.
	 * @param string $file      Source path, named in diagnostics.
	 * @return int Post ID.
	 * @throws SourceException With code `import_failed` when WordPress rejects the record or changes its slug.
	 */
	private function insert( string $post_type, string $slug, string $title, string $content, string $excerpt, string $file ): int {
		// wp_insert_post() unslashes its input, so slash it first to keep backslashes and quotes intact.
		$post_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => $post_type,
					'post_status'  => 'publish',
					'post_name'    => $slug,
					'post_title'   => $title,
					'post_content' => MediaReferences::to_wordpress( $content, wp_get_upload_dir()['baseurl'], $this->media_ids ),
					'post_excerpt' => $excerpt,
				)
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			throw SourceException::from_wp_error( $post_id, $file );
		}

		// WordPress makes a slug unique among all records of the type, so a clash with an earlier record would silently rename this one.
		if ( rawurldecode( get_post( $post_id )->post_name ) !== $slug ) {
			throw SourceException::create( 'import_failed', sprintf( /* translators: %s: slug WordPress chose. */ __( 'WordPress cannot use this slug; it would become "%s". Rename the item.', 'staticberg' ), rawurldecode( get_post( $post_id )->post_name ) ), $file );
		}

		return $post_id;
	}

	/**
	 * Stores the global styles in the active theme's user record, which WordPress creates on demand.
	 *
	 * @param \stdClass $styles Parsed `theme.json` overrides.
	 * @throws SourceException With code `import_failed` when the record cannot be stored.
	 */
	private function import_global_styles( \stdClass $styles ): void {
		$record = GlobalStylesDocument::to_record( $styles, \WP_Theme_JSON::LATEST_SCHEMA );
		// Text conversion is safe because media and font references only ever sit inside quoted JSON strings.
		$text = FontReferences::to_wordpress( MediaReferences::to_wordpress( SourceJson::encode_native( $record ), wp_get_upload_dir()['baseurl'], $this->media_ids ), wp_get_font_dir()['baseurl'] );

		$post_id = \WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
		if ( $post_id <= 0 ) {
			throw SourceException::create( 'import_failed', __( 'WordPress could not create its record of global styles.', 'staticberg' ), GlobalStylesDocument::PATH );
		}
		$result = wp_update_post(
			wp_slash(
				array(
					'ID'           => $post_id,
					'post_content' => (string) wp_json_encode( json_decode( $text ) ),
				)
			),
			true
		);
		if ( is_wp_error( $result ) ) {
			throw SourceException::from_wp_error( $result, GlobalStylesDocument::PATH );
		}

		// Later requests in this process, such as a build right after import, must see the new styles.
		\WP_Theme_JSON_Resolver::clean_cached_data();
		if ( function_exists( 'wp_clean_theme_json_cache' ) ) {
			wp_clean_theme_json_cache();
		}
	}
}
