<?php
/**
 * Exports the active theme's customizations: templates, parts, global styles, patterns, and navigation menus.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Reads design records through WordPress's post and taxonomy APIs and writes them to source.
 *
 * Only the active theme's templates, parts, and global styles are exported, because those of other
 * themes are not used by the site. {@see self::inactive_theme_records()} reports what is left out.
 */
final class DesignExporter {
	/**
	 * Creates an exporter.
	 *
	 * @param ContentExporter $content Converter for every block markup string.
	 * @param ExportedMedia   $media   Collector of the uploaded files that design uses.
	 * @param ExportedFonts   $fonts   Collector of the font files that design uses.
	 */
	public function __construct(
		private readonly ContentExporter $content,
		private readonly ExportedMedia $media,
		private readonly ExportedFonts $fonts
	) {}

	/**
	 * Maps the IDs of published patterns and navigation menus to their slugs.
	 *
	 * Content can point at any of them, so this is needed before any markup is converted.
	 *
	 * @return array{pattern: array<int, string>, navigation: array<int, string>} Slug by database ID.
	 */
	public static function reference_maps(): array {
		$maps = array(
			'pattern'    => array(),
			'navigation' => array(),
		);
		foreach ( array(
			'pattern'    => 'wp_block',
			'navigation' => 'wp_navigation',
		) as $kind => $post_type ) {
			foreach ( self::published( $post_type ) as $post ) {
				$maps[ $kind ][ $post->ID ] = rawurldecode( $post->post_name );
			}
		}

		return $maps;
	}

	/**
	 * Writes the design files.
	 *
	 * Navigation menus come last because an automatic menu is exported only when other markup uses it.
	 *
	 * @param SourceWriter $writer Snapshot writer.
	 * @return array{templates: int, parts: int, patterns: int, menus: int, fonts: int, warnings: string[]} Counts of exported records and non-fatal warnings.
	 * @throws SourceException When a record cannot be represented, a reference is broken, or two entities collide.
	 */
	public function write( SourceWriter $writer ): array {
		$templates = $this->write_templates( $writer, 'wp_template', TemplatesDocument::TEMPLATE );
		$parts     = $this->write_templates( $writer, 'wp_template_part', TemplatesDocument::PART );
		$styles    = $this->global_styles();
		$warnings  = array();
		if ( null !== $styles ) {
			$writer->write( GlobalStylesDocument::PATH, $styles );
			$warnings = self::external_font_warnings( GlobalStylesDocument::parse( $styles ) );
		}
		$fonts = ( new FontExporter( $this->fonts ) )->families();
		if ( array() !== $fonts ) {
			$writer->write( FontsDocument::PATH, FontsDocument::serialize( $fonts ) );
		}
		// After the styles and the families, which are all that refer to font files.
		$this->fonts->write( $writer );
		$categories = $this->pattern_categories();
		$patterns   = $this->patterns();
		$menus      = $this->menus();

		$details = TemplatesDocument::serialize( $templates, $parts );
		if ( '' !== $details ) {
			$writer->write( TemplatesDocument::PATH, $details );
		}
		$pattern_file = PatternsDocument::serialize( $categories, $patterns );
		if ( '' !== $pattern_file ) {
			$writer->write( PatternsDocument::PATH, $pattern_file );
		}
		$menu_file = NavigationDocument::serialize( $menus );
		if ( '' !== $menu_file ) {
			$writer->write( NavigationDocument::PATH, $menu_file );
		}

		return array(
			'templates' => count( $templates ),
			'parts'     => count( $parts ),
			'patterns'  => count( $patterns ),
			'menus'     => count( $menus ),
			'fonts'     => count( $fonts ),
			'warnings'  => $warnings,
		);
	}

	/**
	 * Reports the active fonts that the published site will download from another server.
	 *
	 * Such files are kept as URLs rather than copied into source, so the site depends on that server.
	 *
	 * @param \stdClass $styles Exported global styles.
	 * @return string[] Plain-text warnings, one per font family.
	 */
	private static function external_font_warnings( \stdClass $styles ): array {
		$warnings = array();
		foreach ( GlobalStylesDocument::external_fonts( $styles ) as $family => $hosts ) {
			$warnings[] = sprintf(
				/* translators: 1: font family name, 2: comma-separated host names. */
				__( 'The font "%1$s" loads files from %2$s, which are not copied into source. The published site will depend on that server.', 'staticberg' ),
				$family,
				implode( ', ', $hosts )
			);
		}

		return $warnings;
	}

	/**
	 * Describes the design records of themes that are not active, which source leaves out.
	 *
	 * @return string[] Plain-text warnings.
	 */
	public static function inactive_theme_records(): array {
		$active   = get_stylesheet();
		$warnings = array();
		foreach ( array(
			'wp_template'      => __( 'templates', 'staticberg' ),
			'wp_template_part' => __( 'template parts', 'staticberg' ),
			'wp_global_styles' => __( 'global styles', 'staticberg' ),
		) as $post_type => $label ) {
			$themes = array();
			foreach ( self::published( $post_type ) as $post ) {
				foreach ( (array) wp_get_object_terms( $post->ID, 'wp_theme', array( 'fields' => 'names' ) ) as $theme ) {
					if ( $theme !== $active && ! ( 'wp_global_styles' === $post_type && DesignRecords::is_automatic( $post ) ) ) {
						$themes[ $theme ] = true;
					}
				}
			}
			if ( array() !== $themes ) {
				$warnings[] = sprintf(
					/* translators: 1: kind of design record, 2: comma-separated theme names. */
					__( 'Customized %1$s of inactive themes (%2$s) are not exported. Activate that theme to export them.', 'staticberg' ),
					$label,
					implode( ', ', array_keys( $themes ) )
				);
			}
		}

		return $warnings;
	}

	/**
	 * Lists the published records of a design post type.
	 *
	 * @param string $post_type Post type.
	 * @return \WP_Post[] Records in ID order.
	 */
	private static function published( string $post_type ): array {
		return get_posts(
			array(
				'post_type'   => $post_type,
				'post_status' => 'publish',
				'numberposts' => -1,
				'orderby'     => 'ID',
				'order'       => 'ASC',
			)
		);
	}

	/**
	 * Writes the customized templates or parts of the active theme as files.
	 *
	 * @param SourceWriter $writer    Snapshot writer.
	 * @param string       $post_type `wp_template` or `wp_template_part`.
	 * @param string       $kind      {@see TemplatesDocument::TEMPLATE} or {@see TemplatesDocument::PART}.
	 * @return array<string, array<string, mixed>> Details for `templates.json` by slug.
	 * @throws SourceException When a slug cannot be a file name or the markup cannot be exported.
	 */
	private function write_templates( SourceWriter $writer, string $post_type, string $kind ): array {
		$details = array();
		$posts   = get_posts(
			array(
				'post_type'   => $post_type,
				'post_status' => 'publish',
				'numberposts' => -1,
				'orderby'     => 'ID',
				'order'       => 'ASC',
				'tax_query'   => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Needed to find the active theme's records; there are few.
					array(
						'taxonomy' => 'wp_theme',
						'field'    => 'name',
						'terms'    => get_stylesheet(),
					),
				),
			)
		);
		foreach ( $posts as $post ) {
			$slug = rawurldecode( $post->post_name );
			$file = TemplatesDocument::file_path( $kind, $slug );
			if ( ! TemplatesDocument::is_file_slug( $slug ) ) {
				throw SourceException::create( 'invalid_path', __( 'The slug must use only lowercase letters, numbers, hyphens, and underscores to be a file name. Rename the template in the Site Editor.', 'staticberg' ), $file );
			}
			// Files end with a newline, which the reader strips again.
			$writer->write( $file, $this->content->to_portable( $post->post_content, $file ) . "\n" );

			$details[ $slug ] = array(
				'title'       => $post->post_title,
				'description' => $post->post_excerpt,
			);
			if ( TemplatesDocument::TEMPLATE === $kind ) {
				$details[ $slug ]['suggestion'] = (bool) get_post_meta( $post->ID, 'is_wp_suggestion', true );
			} else {
				$areas                    = wp_get_object_terms( $post->ID, 'wp_template_part_area', array( 'fields' => 'names' ) );
				$details[ $slug ]['area'] = is_array( $areas ) && isset( $areas[0] ) && TemplatesDocument::UNCATEGORIZED !== $areas[0] ? $areas[0] : '';
			}
		}

		return $details;
	}

	/**
	 * Reads the site's global styles, with media converted to portable paths.
	 *
	 * @return string|null File contents, or null when nothing is customized.
	 * @throws SourceException When the styles reference media that cannot be exported.
	 */
	private function global_styles(): ?string {
		$record = \WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme(), false );
		$styles = isset( $record['post_content'] ) ? GlobalStylesDocument::from_record( $record['post_content'] ) : null;
		if ( null === $styles ) {
			return null;
		}

		$uploads_url = wp_get_upload_dir()['baseurl'];
		$file        = GlobalStylesDocument::PATH;
		// Fonts first: they sit inside the uploads directory, so media conversion would take them for attachments. A font URL is a quoted JSON string, which makes text conversion safe.
		$styles = GlobalStylesDocument::parse( $this->fonts->to_portable( SourceJson::encode_native( $styles ), $file ) );
		foreach ( GlobalStylesMedia::find_ids( $styles, $uploads_url ) as $attachment_id ) {
			$this->media->register_id( $attachment_id, $file );
		}
		foreach ( MediaReferences::find_upload_paths( SourceJson::encode_native( $styles ), $uploads_url ) as $upload_path ) {
			$this->media->register_url( $upload_path, $file );
		}
		$paths  = $this->media->paths_by_id();
		$styles = GlobalStylesMedia::remap( $styles, static fn( int|string $id ): int|string => is_int( $id ) ? ( $paths[ $id ] ?? $id ) : $id );

		// URLs convert as text, which is safe here: they only ever sit inside quoted JSON strings.
		return SiteLinks::json_to_portable( MediaReferences::to_portable( GlobalStylesDocument::serialize( $styles ), $uploads_url, array(), $this->media->renamed() ), home_url() );
	}

	/**
	 * Lists the categories of patterns.
	 *
	 * @return array<int, array<string, string>> Categories in {@see PatternsDocument} shape.
	 */
	private function pattern_categories(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => 'wp_pattern_category',
				'hide_empty' => false,
			)
		);

		return array_map(
			static fn( \WP_Term $term ): array => array(
				'slug'        => rawurldecode( $term->slug ),
				// WordPress HTML-escapes term names when saving, so decoding them is the exact inverse.
				'name'        => wp_specialchars_decode( $term->name, ENT_QUOTES ),
				'description' => $term->description,
			),
			is_array( $terms ) ? $terms : array()
		);
	}

	/**
	 * Converts every published pattern.
	 *
	 * @return array<int, array<string, mixed>> Patterns in {@see PatternsDocument} shape.
	 * @throws SourceException When markup cannot be exported.
	 */
	private function patterns(): array {
		$patterns = array();
		foreach ( self::published( 'wp_block' ) as $post ) {
			$slug       = rawurldecode( $post->post_name );
			$categories = array_map( 'rawurldecode', (array) wp_get_object_terms( $post->ID, 'wp_pattern_category', array( 'fields' => 'slugs' ) ) );
			$patterns[] = array(
				'slug'        => $slug,
				'title'       => $post->post_title,
				'description' => $post->post_excerpt,
				// Synced is WordPress's default and has no stored value.
				'sync'        => 'unsynced' === get_post_meta( $post->ID, 'wp_pattern_sync_status', true ) ? 'unsynced' : 'synced',
				'categories'  => $categories,
				'content'     => $this->content->to_portable( $post->post_content, PatternsDocument::PATH . ' (pattern "' . $slug . '")' ),
			);
		}

		return $patterns;
	}

	/**
	 * Converts the navigation menus that source needs.
	 *
	 * WordPress creates a menu holding every page by itself when a theme shows navigation that has none. It carries no
	 * choice of the site's owner, so it is exported only if some markup points at it.
	 *
	 * @return array<int, array<string, string>> Menus in {@see NavigationDocument} shape.
	 * @throws SourceException When markup cannot be exported.
	 */
	private function menus(): array {
		$menus = array();
		foreach ( self::published( 'wp_navigation' ) as $post ) {
			// Import generates the documentation menu again; markup may still point at it by slug.
			if ( '' !== GeneratedPages::get_instance()->source_file( $post->ID ) ) {
				continue;
			}
			if ( DesignRecords::is_automatic( $post ) && ! $this->content->is_used( 'navigation', $post->ID ) ) {
				continue;
			}
			$slug    = rawurldecode( $post->post_name );
			$menus[] = array(
				'slug'    => $slug,
				'title'   => $post->post_title,
				'content' => $this->content->to_portable( $post->post_content, NavigationDocument::PATH . ' (menu "' . $slug . '")' ),
			);
		}

		return $menus;
	}
}
