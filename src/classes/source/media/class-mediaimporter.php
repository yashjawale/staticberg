<?php
/**
 * Imports source media files into the media library.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Copies files into the uploads directory at their source paths and registers them as attachments.
 */
final class MediaImporter {
	/**
	 * Checks that every file may be uploaded, before anything is imported.
	 *
	 * @param array<string, array{file: string, alt: string, caption: string, description: string}> $media Source media.
	 * @throws SourceException With code `unsupported_file` for file types WordPress does not allow, or `io_error` when uploads are unavailable.
	 */
	public function assert_allowed( array $media ): void {
		$uploads = wp_get_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			throw SourceException::create( 'io_error', (string) $uploads['error'] );
		}
		foreach ( array_keys( $media ) as $path ) {
			// This respects the site's allowed upload types, so source cannot smuggle executable files into uploads.
			if ( false === wp_check_filetype( $path )['type'] ) {
				throw SourceException::create( 'unsupported_file', __( 'WordPress does not allow uploading files of this type.', 'staticberg' ), $path );
			}
		}
	}

	/**
	 * Imports the files.
	 *
	 * @param array<string, array{file: string, alt: string, caption: string, description: string}> $media     Source media by portable path.
	 * @param string                                                                                $site_icon Portable path of the file that is the site icon, which WordPress treats differently, or an empty string.
	 * @return array<string, int> Attachment ID by portable media path.
	 * @throws SourceException With code `io_error` when a file already exists, or `import_failed` when WordPress rejects an attachment.
	 */
	public function import( array $media, string $site_icon = '' ): array {
		// These admin files are not loaded outside wp-admin but provide thumbnail generation.
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$uploads = wp_get_upload_dir();
		$ids     = array();
		foreach ( $media as $path => $item ) {
			$relative = substr( $path, strlen( MediaReferences::PREFIX ) );
			$target   = $uploads['basedir'] . '/' . $relative;
			// Never overwrite: an existing upload means the site was not empty, for example after a failed import whose files were not cleared.
			if ( file_exists( $target ) ) {
				throw SourceException::create( 'site_not_empty', __( 'A file already exists at this upload path. Reset the site, including its uploads folder, and import again.', 'staticberg' ), $path );
			}
			SourceFilesystem::copy_file( $item['file'], $target );

			$attachment_id = wp_insert_attachment(
				wp_slash(
					array(
						'post_mime_type' => wp_check_filetype( $relative )['type'],
						'post_title'     => pathinfo( $relative, PATHINFO_FILENAME ),
						'post_content'   => $item['description'],
						'post_excerpt'   => $item['caption'],
						'post_status'    => 'inherit',
						'guid'           => $uploads['baseurl'] . '/' . $relative,
					)
				),
				$target,
				0,
				true
			);
			if ( is_wp_error( $attachment_id ) ) {
				throw SourceException::from_wp_error( $attachment_id, $path );
			}
			if ( '' !== $item['alt'] ) {
				update_post_meta( $attachment_id, '_wp_attachment_image_alt', wp_slash( $item['alt'] ) );
			}
			// Sizes such as photo-300x225.png are regenerated here, so source stores only the original file.
			$this->generate_metadata( $attachment_id, $target, $path === $site_icon );

			$ids[ $path ] = $attachment_id;
		}

		return $ids;
	}

	/**
	 * Generates an attachment's sizes and stores them.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $file          Absolute path of the main file.
	 * @param bool   $site_icon     Whether the file is the site icon.
	 */
	private function generate_metadata( int $attachment_id, string $file, bool $site_icon ): void {
		if ( ! $site_icon ) {
			wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $file ) );
			return;
		}

		// WordPress crops a site icon into the sizes browsers and devices ask for, and hides the result from the media library.
		// This is the same setup its own cropping runs, so the imported icon is served exactly like the original.
		require_once ABSPATH . 'wp-admin/includes/class-wp-site-icon.php';
		$icon = new \WP_Site_Icon();
		update_post_meta( $attachment_id, '_wp_attachment_context', 'site-icon' );
		add_filter( 'intermediate_image_sizes_advanced', array( $icon, 'additional_sizes' ) );
		try {
			wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $file ) );
		} finally {
			remove_filter( 'intermediate_image_sizes_advanced', array( $icon, 'additional_sizes' ) );
		}
	}
}
