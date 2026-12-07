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

		$site_json = SourceFilesystem::read_file( $configuration['site.json'] );
		$settings  = SiteSettingsDocument::parse( $site_json );
		$theme     = SiteSettingsDocument::parse_theme( $site_json );
		$source    = new Source(
			$settings,
			$taxonomies['categories'],
			$taxonomies['tags'],
			$this->read_media( $directory, $configuration['media.json'] ?? null ),
			$this->read_documents( $directory ),
			$theme,
			$this->read_theme( $directory, $theme )
		);
		( new SourceValidator() )->validate( $source );

		return $source;
	}

	/**
	 * Lists the files of a local theme. Other directories under `themes/` belong to the user and are ignored.
	 *
	 * @param string           $directory Source directory.
	 * @param ThemeDeclaration $theme     Declared theme.
	 * @return array<string, string> Theme-relative path => absolute path; empty unless the theme is local.
	 * @throws SourceException With code `missing_reference` when the directory is absent, or a theme validation code.
	 */
	private function read_theme( string $directory, ThemeDeclaration $theme ): array {
		if ( ThemeDeclaration::LOCAL !== $theme->source ) {
			return array();
		}

		$path = 'themes/' . $theme->slug;
		// A symlinked theme directory could point outside the source.
		if ( ! is_dir( $directory . '/' . $path ) || is_link( $directory . '/themes' ) || is_link( $directory . '/' . $path ) ) {
			throw SourceException::create( 'missing_reference', __( 'The local theme directory declared in .staticberg/site.json does not exist.', 'staticberg' ), $path );
		}
		$files = ThemeFiles::list( $directory . '/' . $path );
		ThemeFiles::assert_block_theme( $files, $path );

		return $files;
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
