<?php
/**
 * Tracks the uploaded files that exported content depends on.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Resolves attachments to portable media paths and later writes only the files that were referenced.
 */
final class ExportedMedia {
	/**
	 * Portable media path of each referenced attachment's main file, by attachment ID.
	 *
	 * @var array<int, string>
	 */
	private array $paths = array();

	/**
	 * Referenced upload paths that import will generate under another name, keyed by the current path.
	 *
	 * @var array<string, string>
	 */
	private array $renamed = array();

	/**
	 * Creates a collector.
	 *
	 * @param string $uploads_dir Absolute uploads directory.
	 * @param string $uploads_url Uploads base URL.
	 */
	public function __construct(
		private readonly string $uploads_dir,
		private readonly string $uploads_url
	) {}

	/**
	 * Gets the portable media paths resolved so far, for {@see MediaReferences::to_portable()}.
	 *
	 * @return array<int, string> Portable path by attachment ID.
	 */
	public function paths_by_id(): array {
		return $this->paths;
	}

	/**
	 * Gets the upload paths to rename, for {@see MediaReferences::to_portable()}.
	 *
	 * @return array<string, string> New path by current path, relative to the uploads directory.
	 */
	public function renamed(): array {
		return $this->renamed;
	}

	/**
	 * Registers an attachment that content references by ID.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $document_file Source path of the referencing document, for diagnostics.
	 * @return string Portable media path of the attachment's main file.
	 * @throws SourceException With code `missing_reference` when the attachment or its file does not exist, or `invalid_path` when its name is not portable.
	 */
	public function register_id( int $attachment_id, string $document_file ): string {
		if ( isset( $this->paths[ $attachment_id ] ) ) {
			return $this->paths[ $attachment_id ];
		}

		$relative = 'attachment' === get_post_type( $attachment_id ) ? (string) get_post_meta( $attachment_id, '_wp_attached_file', true ) : '';
		if ( '' === $relative || ! is_file( $this->uploads_dir . '/' . $relative ) ) {
			throw SourceException::create(
				'missing_reference',
				sprintf(
					/* translators: %d: attachment ID. */
					__( 'It references media library item %d, whose file does not exist.', 'staticberg' ),
					$attachment_id
				),
				$document_file
			);
		}
		$path = MediaReferences::PREFIX . $relative;
		SourcePath::assert_safe( $path );

		$this->paths[ $attachment_id ] = $path;

		return $path;
	}

	/**
	 * Registers the attachment behind an upload URL, which may name a generated size.
	 *
	 * @param string $upload_path   Path relative to the uploads directory, such as `2026/10/photo-300x225.png`.
	 * @param string $document_file Source path of the referencing document, for diagnostics.
	 * @throws SourceException With code `missing_reference` when the URL is not a media library file, the file is missing, or import could not recreate it.
	 */
	public function register_url( string $upload_path, string $document_file ): void {
		$attachment_id = $this->find_attachment( $upload_path );
		if ( 0 === $attachment_id || ! is_file( $this->uploads_dir . '/' . $upload_path ) ) {
			throw SourceException::create(
				'missing_reference',
				sprintf(
					/* translators: %s: upload path. */
					__( 'It references the upload "%s", which is not a file in the media library.', 'staticberg' ),
					$upload_path
				),
				$document_file
			);
		}

		$main_path = substr( $this->register_id( $attachment_id, $document_file ), strlen( MediaReferences::PREFIX ) );
		$new_path  = $this->name_after_import( $upload_path, $main_path, $attachment_id, $document_file );
		if ( $new_path !== $upload_path ) {
			$this->renamed[ $upload_path ] = $new_path;
		}
	}

	/**
	 * Finds the attachment that owns an upload URL.
	 *
	 * WordPress only matches an attachment's main file. For a large or sideways photo that is a `-scaled` or
	 * `-rotated` copy, while its sizes are still named after the original upload.
	 *
	 * @param string $upload_path Path relative to the uploads directory.
	 * @return int Attachment ID, or 0 when the media library has no such file.
	 */
	private function find_attachment( string $upload_path ): int {
		foreach ( MediaReferences::main_file_candidates( $upload_path ) as $candidate ) {
			foreach ( array( '', '-scaled', '-rotated' ) as $suffix ) {
				$main          = (string) preg_replace( '/(\.[A-Za-z0-9]+)$/', $suffix . '$1', $candidate );
				$attachment_id = attachment_url_to_postid( $this->uploads_url . '/' . $main );
				// A suffixed match counts only if that attachment really was made from the referenced upload.
				if ( 0 < $attachment_id && ( '' === $suffix || ( wp_get_attachment_metadata( $attachment_id )['original_image'] ?? '' ) === wp_basename( $candidate ) ) ) {
					return $attachment_id;
				}
			}
		}

		return 0;
	}

	/**
	 * Works out what a referenced file will be called after import.
	 *
	 * Source stores the main file only. When WordPress made that file from a different original, import generates
	 * sizes from the main file instead, so their names change, and so can their height by a pixel of rounding.
	 *
	 * @param string $upload_path   Referenced path, relative to the uploads directory.
	 * @param string $main_path     The attachment's main file, relative to the uploads directory.
	 * @param int    $attachment_id Attachment ID.
	 * @param string $document_file Source path of the referencing document, for diagnostics.
	 * @return string Path the importing site will have.
	 * @throws SourceException With code `missing_reference` when import would not recreate the referenced size.
	 */
	private function name_after_import( string $upload_path, string $main_path, int $attachment_id, string $document_file ): string {
		$metadata = wp_get_attachment_metadata( $attachment_id );
		if ( empty( $metadata['original_image'] ) || $upload_path === $main_path ) {
			return $upload_path;
		}
		$name = wp_basename( $upload_path );
		// The original itself is not stored, so a link to it points at the main file instead.
		if ( $name === $metadata['original_image'] ) {
			return $main_path;
		}

		$registered = wp_get_registered_image_subsizes();
		foreach ( $metadata['sizes'] ?? array() as $size_name => $size ) {
			if ( $size['file'] !== $name || ! isset( $registered[ $size_name ] ) ) {
				continue;
			}
			// The same calculation WordPress will run on the main file during import.
			$dimensions = image_resize_dimensions( $metadata['width'], $metadata['height'], $registered[ $size_name ]['width'], $registered[ $size_name ]['height'], $registered[ $size_name ]['crop'] );
			if ( false !== $dimensions ) {
				return (string) preg_replace( '/(\.[A-Za-z0-9]+)$/', '-' . $dimensions[4] . 'x' . $dimensions[5] . '$1', $main_path );
			}
		}

		throw SourceException::create(
			'missing_reference',
			sprintf(
				/* translators: %s: upload path. */
				__( 'It references the resized image "%s", which import would not recreate. Insert the image again at a current size.', 'staticberg' ),
				$upload_path
			),
			$document_file
		);
	}

	/**
	 * Copies every referenced file into the snapshot and collects its text metadata.
	 *
	 * @param SourceWriter $writer Snapshot writer.
	 * @return array<string, array{alt: string, caption: string, description: string}> Metadata by portable media path.
	 * @throws SourceException When a file cannot be copied or two files collide.
	 */
	public function write( SourceWriter $writer ): array {
		$metadata = array();
		foreach ( $this->paths as $attachment_id => $path ) {
			$writer->copy( $path, $this->uploads_dir . '/' . substr( $path, strlen( MediaReferences::PREFIX ) ) );
			$attachment        = get_post( $attachment_id );
			$metadata[ $path ] = array(
				'alt'         => (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
				'caption'     => $attachment instanceof \WP_Post ? $attachment->post_excerpt : '',
				'description' => $attachment instanceof \WP_Post ? $attachment->post_content : '',
			);
		}

		return $metadata;
	}
}
