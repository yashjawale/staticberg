<?php
/**
 * Reads a portable source directory into a validated model.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Reads only the paths the source format owns, rejecting files this version does not define.
 */
final class SourceReader {
	/**
	 * Files that may exist in `.staticberg/`.
	 *
	 * @var string[]
	 */
	private const CONFIGURATION_FILES = array( SiteSettingsDocument::PATH, TaxonomiesDocument::PATH, MediaDocument::PATH );

	/**
	 * Reads and validates a source directory.
	 *
	 * @param string $directory Directory containing `.staticberg/site.json`.
	 * @return Source Validated source.
	 * @throws SourceException With a code describing the first problem found; the message names the affected file.
	 */
	public function read( string $directory ): Source {
		$configuration = SourceFilesystem::list_files( $directory . '/.staticberg' );
		if ( ! isset( $configuration['site.json'] ) ) {
			throw SourceException::create( 'invalid_file', __( 'This is not a Staticberg source: .staticberg/site.json is missing.', 'staticberg' ), SiteSettingsDocument::PATH );
		}
		foreach ( array_keys( $configuration ) as $name ) {
			if ( ! in_array( '.staticberg/' . $name, self::CONFIGURATION_FILES, true ) ) {
				throw SourceException::create( 'unsupported_file', __( 'This file is not part of the source format supported by this version of Staticberg.', 'staticberg' ), '.staticberg/' . $name );
			}
		}

		$taxonomies = isset( $configuration['taxonomies.json'] )
			? TaxonomiesDocument::parse( SourceFilesystem::read_file( $configuration['taxonomies.json'] ) )
			: array(
				'categories' => array(),
				'tags'       => array(),
			);

		$source = new Source(
			SiteSettingsDocument::parse( SourceFilesystem::read_file( $configuration['site.json'] ) ),
			$taxonomies['categories'],
			$taxonomies['tags'],
			$this->read_media( $directory, $configuration['media.json'] ?? null ),
			$this->read_documents( $directory )
		);
		( new SourceValidator() )->validate( $source );

		return $source;
	}

	/**
	 * Lists uploaded files and attaches their metadata.
	 *
	 * @param string      $directory     Source directory.
	 * @param string|null $metadata_file Absolute path of `.staticberg/media.json`, if present.
	 * @return array<string, array{file: string, alt: string, caption: string, description: string}> Media by portable path.
	 * @throws SourceException With code `missing_reference` when metadata names a file that does not exist.
	 */
	private function read_media( string $directory, ?string $metadata_file ): array {
		$media = array();
		foreach ( SourceFilesystem::list_files( $directory . '/public/media' ) as $relative => $absolute ) {
			// Dotfiles such as .gitkeep keep empty directories in Git and are not uploads.
			if ( ! str_starts_with( basename( $relative ), '.' ) ) {
				$media[ MediaReferences::PREFIX . $relative ] = array(
					'file'        => $absolute,
					'alt'         => '',
					'caption'     => '',
					'description' => '',
				);
			}
		}

		$metadata = null === $metadata_file ? array() : MediaDocument::parse( SourceFilesystem::read_file( $metadata_file ) );
		foreach ( $metadata as $path => $fields ) {
			if ( ! isset( $media[ $path ] ) ) {
				throw SourceException::create( 'missing_reference', sprintf( /* translators: %s: media path. */ __( 'The metadata refers to "%s", which does not exist.', 'staticberg' ), $path ), MediaDocument::PATH );
			}
			$media[ $path ] = $fields + $media[ $path ];
		}

		return $media;
	}

	/**
	 * Parses every post and page file.
	 *
	 * @param string $directory Source directory.
	 * @return ContentDocument[] Documents in path order: posts, then pages.
	 * @throws SourceException With code `unsupported_file` for unexpected files, or `invalid_file` for malformed documents.
	 */
	private function read_documents( string $directory ): array {
		$documents = array();
		foreach ( SourceFilesystem::list_files( $directory . '/content' ) as $relative => $absolute ) {
			$path = 'content/' . $relative;
			// Posts are flat; pages nest to record their parents. Nothing else belongs in content/.
			if ( preg_match( '#^content/posts/([^/]+)\.html$#', $path, $match ) ) {
				$type = ContentDocument::POST;
			} elseif ( preg_match( '#^content/pages/(.+)\.html$#', $path, $match ) ) {
				$type = ContentDocument::PAGE;
			} else {
				throw SourceException::create( 'unsupported_file', __( 'Only content/posts/<slug>.html and content/pages/<path>.html files are supported.', 'staticberg' ), $path );
			}
			$documents[] = ContentDocument::parse( $type, $match[1], SourceFilesystem::read_file( $absolute ) );
		}

		return $documents;
	}
}
