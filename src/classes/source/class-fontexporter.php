<?php
/**
 * Exports the fonts installed in the Font Library.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Reads font families and their faces through WordPress's post API.
 *
 * WordPress stores a family as a `wp_font_family` post (title, slug, and a JSON `fontFamily` and `preview`) and each
 * face as a child `wp_font_face` post whose JSON content is the face's `theme.json` settings. The files sit in the fonts directory.
 */
final class FontExporter {
	/**
	 * Creates an exporter.
	 *
	 * @param ExportedFonts $fonts Collector of the font files that source needs.
	 */
	public function __construct( private readonly ExportedFonts $fonts ) {}

	/**
	 * Lists the installed families with portable file references.
	 *
	 * @return array<int, array<string, mixed>> Families in {@see FontsDocument} shape.
	 * @throws SourceException When a face cannot be read or refers to a missing file.
	 */
	public function families(): array {
		$families = array();
		foreach ( self::published( 'wp_font_family' ) as $post ) {
			$slug     = rawurldecode( $post->post_name );
			$settings = json_decode( $post->post_content, true );
			$settings = is_array( $settings ) ? $settings : array();

			$faces = array();
			foreach ( self::published( 'wp_font_face', $post->ID ) as $face ) {
				$faces[] = $this->face( $face, FontsDocument::PATH . ' (font "' . $slug . '")' );
			}
			$families[] = array(
				'slug'       => $slug,
				'name'       => $post->post_title,
				'fontFamily' => (string) ( $settings['fontFamily'] ?? '' ),
				'preview'    => (string) ( $settings['preview'] ?? '' ),
				'faces'      => $faces,
			);
		}

		return $families;
	}

	/**
	 * Converts a face's settings.
	 *
	 * @param \WP_Post $post Font face post.
	 * @param string   $file Source path with the family, named in diagnostics.
	 * @return array<string, mixed> Face settings with portable `src`.
	 * @throws SourceException With code `unsupported_feature` when the stored settings are unusable.
	 */
	private function face( \WP_Post $post, string $file ): array {
		$settings = json_decode( $post->post_content, true );
		if ( ! is_array( $settings ) || empty( $settings['fontFamily'] ) || empty( $settings['src'] ) ) {
			throw SourceException::create( 'unsupported_feature', __( 'A font face has no readable settings. Remove the font in the Font Library and install it again.', 'staticberg' ), $file );
		}

		// WordPress stores `src` as a string for one file, which source keeps, and as a list for several.
		$face        = array_intersect_key( $settings, array_flip( FontsDocument::FACE_KEYS ) );
		$face['src'] = is_array( $face['src'] )
			? array_map( fn( mixed $src ): string => $this->fonts->portable_source( (string) $src, $file ), array_values( $face['src'] ) )
			: $this->fonts->portable_source( (string) $face['src'], $file );

		return $face;
	}

	/**
	 * Lists the published font posts of a type.
	 *
	 * @param string $post_type `wp_font_family` or `wp_font_face`.
	 * @param int    $parent_id Parent family when listing faces; zero lists all families.
	 * @return \WP_Post[] Posts in ID order.
	 */
	private static function published( string $post_type, int $parent_id = 0 ): array {
		$arguments = array(
			'post_type'   => $post_type,
			'post_status' => 'publish',
			'numberposts' => -1,
			'orderby'     => 'ID',
			'order'       => 'ASC',
		);
		if ( 0 < $parent_id ) {
			$arguments['post_parent'] = $parent_id;
		}

		return get_posts( $arguments );
	}
}
