<?php
/**
 * Imports Font Library fonts.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Copies font files into WordPress's fonts directory and creates the family and face records the Font Library lists.
 */
final class FontImporter {
	/**
	 * Checks that every file is a font type the Font Library accepts, before anything is imported.
	 *
	 * @param array<string, string> $files Absolute path of each font file, by portable path.
	 * @throws SourceException With code `unsupported_file` for other file types, or `io_error` when the fonts directory is unavailable.
	 */
	public function assert_allowed( array $files ): void {
		if ( array() === $files ) {
			return;
		}
		$directory = wp_font_dir();
		if ( ! empty( $directory['error'] ) ) {
			throw SourceException::create( 'io_error', (string) $directory['error'] );
		}
		foreach ( array_keys( $files ) as $path ) {
			if ( false === wp_check_filetype( $path, \WP_Font_Utils::get_allowed_font_mime_types() )['type'] ) {
				throw SourceException::create( 'unsupported_file', __( 'The Font Library only supports woff2, woff, ttf, and otf font files.', 'staticberg' ), $path );
			}
		}
	}

	/**
	 * Imports the files and the font families.
	 *
	 * @param array<string, string>            $files    Absolute path of each font file, by portable path.
	 * @param array<int, array<string, mixed>> $families Families from {@see FontsDocument}.
	 * @return int Number of imported families.
	 * @throws SourceException With code `site_not_empty` when a file exists already, or `import_failed` when WordPress rejects a record.
	 */
	public function import( array $files, array $families ): int {
		$directory = wp_font_dir();
		foreach ( $files as $path => $absolute ) {
			$target = $directory['basedir'] . '/' . substr( $path, strlen( FontReferences::PREFIX ) );
			// Never overwrite: an existing font means the site was not empty, for example after a failed import whose files were not cleared.
			if ( file_exists( $target ) ) {
				throw SourceException::create( 'site_not_empty', __( 'A font file already exists at this path. Reset the site, including its uploads folder, and import again.', 'staticberg' ), $path );
			}
			SourceFilesystem::copy_file( $absolute, $target );
		}

		foreach ( $families as $family ) {
			$file      = FontsDocument::PATH . ' (font "' . $family['slug'] . '")';
			$family_id = $this->insert(
				array(
					'post_type'    => 'wp_font_family',
					'post_title'   => $family['name'],
					'post_name'    => $family['slug'],
					// The same content WordPress's own endpoint stores: the settings without the name and slug that sit in columns.
					'post_content' => (string) wp_json_encode( array_filter( array_intersect_key( $family, array_flip( array( 'fontFamily', 'preview' ) ) ), static fn( string $value ): bool => '' !== $value ) ),
				),
				$file
			);
			foreach ( $family['faces'] as $face ) {
				$this->import_face( $family_id, $face, $directory, $file );
			}
		}

		return count( $families );
	}

	/**
	 * Creates one face of a family.
	 *
	 * @param int                  $family_id Post ID of the family.
	 * @param array<string, mixed> $face      Face settings with portable `src`.
	 * @param array<string, mixed> $directory Result of `wp_font_dir()`.
	 * @param string               $file      Source path, named in diagnostics.
	 * @throws SourceException With code `import_failed` when WordPress rejects or alters the record.
	 */
	private function import_face( int $family_id, array $face, array $directory, string $file ): void {
		$convert = static fn( string $src ): string => FontReferences::source_to_wordpress( $src, $directory['baseurl'] );
		// A single source stays a string, as WordPress stores it.
		$settings = array( 'src' => is_array( $face['src'] ) ? array_map( $convert, $face['src'] ) : $convert( $face['src'] ) ) + $face;
		$files    = array();
		foreach ( (array) $face['src'] as $src ) {
			if ( str_starts_with( $src, FontReferences::PREFIX ) ) {
				// Recorded so WordPress deletes the files with the face.
				$files[] = substr( $src, strlen( FontReferences::PREFIX ) );
			}
		}

		// WordPress names a face after the properties that tell it apart, which also makes a duplicate visible.
		$title   = \WP_Font_Utils::get_font_face_slug( $settings );
		$face_id = $this->insert(
			array(
				'post_type'    => 'wp_font_face',
				'post_parent'  => $family_id,
				'post_title'   => $title,
				'post_name'    => sanitize_title( $title ),
				'post_content' => (string) wp_json_encode( $settings ),
			),
			$file
		);
		foreach ( $files as $relative ) {
			add_post_meta( $face_id, '_wp_font_face_file', $relative );
		}
	}

	/**
	 * Inserts a published font record.
	 *
	 * @param array<string, mixed> $post Post fields, unslashed.
	 * @param string               $file Source path, named in diagnostics.
	 * @return int Post ID.
	 * @throws SourceException With code `import_failed` when WordPress rejects the record or changes its slug.
	 */
	private function insert( array $post, string $file ): int {
		// wp_insert_post() unslashes its input, so slash it first to keep backslashes and quotes intact.
		$post_id = wp_insert_post( wp_slash( $post + array( 'post_status' => 'publish' ) ), true );
		if ( is_wp_error( $post_id ) ) {
			throw SourceException::from_wp_error( $post_id, $file );
		}
		// WordPress makes a slug unique, so a clash with an earlier record would silently rename this one.
		if ( rawurldecode( get_post( $post_id )->post_name ) !== rawurldecode( $post['post_name'] ) ) {
			throw SourceException::create( 'import_failed', sprintf( /* translators: %s: slug WordPress chose. */ __( 'WordPress cannot use this slug; it would become "%s". Rename the item.', 'staticberg' ), rawurldecode( get_post( $post_id )->post_name ) ), $file );
		}

		return $post_id;
	}
}
