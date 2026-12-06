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
	 * @throws SourceException With code `missing_reference` when the URL is not a media library file or the file is missing.
	 */
	public function register_url( string $upload_path, string $document_file ): void {
		// WordPress only matches an attachment's main file, so look a generated size up by its main file's URL.
		$attachment_id = 0;
		foreach ( MediaReferences::main_file_candidates( $upload_path ) as $candidate ) {
			$attachment_id = attachment_url_to_postid( $this->uploads_url . '/' . $candidate );
			if ( 0 < $attachment_id ) {
				break;
			}
		}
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

		$this->register_id( $attachment_id, $document_file );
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
