<?php
/**
 * Reads a portable source directory into a validated model.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

use Staticberg\Build\UrlParser;

/**
 * Reads only the paths the source format owns, rejecting files this version does not define.
 */
final class SourceReader {
	/**
	 * Files that may exist in `.staticberg/`.
	 *
	 * @var string[]
	 */
	private const CONFIGURATION_FILES = array(
		SiteSettingsDocument::PATH,
		TaxonomiesDocument::PATH,
		MediaDocument::PATH,
		TemplatesDocument::PATH,
		PatternsDocument::PATH,
		NavigationDocument::PATH,
		GlobalStylesDocument::PATH,
		FontsDocument::PATH,
	);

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
			throw SourceException::create( 'invalid_file', __( 'This file is missing, so this is not a Staticberg source.', 'staticberg' ), SiteSettingsDocument::PATH );
		}
		foreach ( array_keys( $configuration ) as $name ) {
			// Template and part markup files sit in subdirectories; every other file is one of the shared JSON files.
			if ( ! in_array( '.staticberg/' . $name, self::CONFIGURATION_FILES, true ) && 1 !== preg_match( '#^(?:templates|parts)/[^/]+\.html$#', $name ) ) {
				throw SourceException::create( 'unsupported_file', __( 'This file is not part of the source format supported by this version of Staticberg.', 'staticberg' ), '.staticberg/' . $name );
			}
		}

		$taxonomies = isset( $configuration['taxonomies.json'] )
			? TaxonomiesDocument::parse( SourceFilesystem::read_file( $configuration['taxonomies.json'] ) )
			: array(
				'categories' => array(),
				'tags'       => array(),
				'taxonomies' => array(),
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
			$this->read_theme( $directory, $theme ),
			$this->read_design( $directory, $configuration ),
			( new DocsReader() )->read( $directory, SiteSettingsDocument::parse_docs( $site_json ) ),
			SiteSettingsDocument::parse_destination( $site_json ),
			SiteSettingsDocument::parse_search( $site_json ),
			SiteSettingsDocument::parse_plugins( $site_json ),
			$taxonomies['taxonomies']
		);
		( new SourceValidator() )->validate( $source );

		return $source;
	}

	/**
	 * Reads only the address a source says its site is published at.
	 *
	 * A build needs it before it changes anything, so this does not read the rest of the source.
	 *
	 * @param string $directory Directory containing `.staticberg/site.json`.
	 * @return string The address, or an empty string when the source gives none.
	 * @throws SourceException With code `invalid_file` when the file is missing, malformed, or holds an unusable address.
	 */
	public function read_destination( string $directory ): string {
		$configuration = SourceFilesystem::list_files( $directory . '/.staticberg' );
		if ( ! isset( $configuration['site.json'] ) ) {
			throw SourceException::create( 'invalid_file', __( 'This file is missing, so this is not a Staticberg source.', 'staticberg' ), SiteSettingsDocument::PATH );
		}

		return SiteSettingsDocument::parse_destination( SourceFilesystem::read_file( $configuration['site.json'] ) );
	}

	/**
	 * Chooses the address a source is built for.
	 *
	 * The source says where its site is published, in `.staticberg/site.json`, and an address given directly takes
	 * precedence, for a build that goes somewhere else, such as a preview. Neither is a guess: without one this fails
	 * before anything is installed or imported, because a wrong address would still pass every check.
	 *
	 * @param string $source_path Source directory, or a ZIP archive of one.
	 * @param string $override    Address given directly, or an empty string.
	 * @return string The address to build for.
	 * @throws SourceException With code `invalid_destination` when the address given is unusable, `destination_required` when neither gives one, or a source validation code when the source cannot be read.
	 */
	public function resolve_destination( string $source_path, string $override = '' ): string {
		$override = trim( $override );
		if ( '' !== $override ) {
			// The same rule as a recorded address, so a value that site.json would refuse cannot arrive by flag or input.
			if ( ! UrlParser::is_destination( $override ) ) {
				throw SourceException::create( 'invalid_destination', __( 'The destination must be an http or https address without spaces, a user name, a password, "?", or "#", such as "https://owner.github.io/project/".', 'staticberg' ), SiteSettingsDocument::PATH );
			}

			return $override;
		}
		$recorded = SourceArchive::with_directory(
			$source_path,
			fn( string $directory ): string => $this->read_destination( $directory )
		);
		if ( '' === $recorded ) {
			throw SourceException::create( 'destination_required', __( 'This source does not say where the site is published. Add "destination" to .staticberg/site.json, or pass --destination.', 'staticberg' ), SiteSettingsDocument::PATH );
		}

		return $recorded;
	}

	/**
	 * Reads the customized templates, template parts, global styles, patterns, navigation menus, and fonts.
	 *
	 * @param string                $directory     Source directory.
	 * @param array<string, string> $configuration Absolute path of each file under `.staticberg/`, by relative path.
	 * @return DesignSource Design records; empty when source has none.
	 * @throws SourceException With code `invalid_file` for malformed files or `missing_reference` for details without a file.
	 */
	private function read_design( string $directory, array $configuration ): DesignSource {
		$details = isset( $configuration['templates.json'] )
			? TemplatesDocument::parse( SourceFilesystem::read_file( $configuration['templates.json'] ) )
			: array(
				TemplatesDocument::TEMPLATE => array(),
				TemplatesDocument::PART     => array(),
			);

		$files = array(
			TemplatesDocument::TEMPLATE => array(),
			TemplatesDocument::PART     => array(),
		);
		foreach ( $configuration as $relative => $absolute ) {
			if ( preg_match( '#^(templates|parts)/([^/]+)\.html$#', $relative, $match ) ) {
				$files[ $match[1] ][ $match[2] ] = $absolute;
			}
		}

		$records = array();
		foreach ( $files as $kind => $paths ) {
			// Details may describe only files that exist, since the markup is the template itself.
			foreach ( array_diff_key( $details[ $kind ], $paths ) as $slug => $unused ) {
				throw SourceException::create( 'missing_reference', __( 'This file describes a template that has no markup file.', 'staticberg' ), TemplatesDocument::PATH . ' (' . $kind . ' "' . $slug . '")' );
			}
			$records[ $kind ] = array();
			foreach ( $paths as $slug => $absolute ) {
				$slug = (string) $slug;
				if ( ! TemplatesDocument::is_file_slug( $slug ) ) {
					throw SourceException::create( 'invalid_path', __( 'The file name must use only lowercase letters, numbers, hyphens, and underscores.', 'staticberg' ), TemplatesDocument::file_path( $kind, $slug ) );
				}
				$records[ $kind ][ $slug ]          = ( $details[ $kind ][ $slug ] ?? array() ) + array(
					'title'       => $slug,
					'description' => '',
					'suggestion'  => false,
					'area'        => '',
				);
				$records[ $kind ][ $slug ]['title'] = '' === $records[ $kind ][ $slug ]['title'] ? $slug : $records[ $kind ][ $slug ]['title'];
				// Files end with a newline that is not part of the markup, as in content documents.
				$markup                               = SourceFilesystem::read_file( $absolute );
				$records[ $kind ][ $slug ]['content'] = str_ends_with( $markup, "\n" ) ? substr( $markup, 0, -1 ) : $markup;
			}
		}

		$patterns = isset( $configuration['patterns.json'] )
			? PatternsDocument::parse( SourceFilesystem::read_file( $configuration['patterns.json'] ) )
			: array(
				'categories' => array(),
				'patterns'   => array(),
			);

		return new DesignSource(
			$records[ TemplatesDocument::TEMPLATE ],
			$records[ TemplatesDocument::PART ],
			isset( $configuration['global-styles.json'] ) ? GlobalStylesDocument::parse( SourceFilesystem::read_file( $configuration['global-styles.json'] ) ) : null,
			$patterns['categories'],
			$patterns['patterns'],
			isset( $configuration['navigation.json'] ) ? NavigationDocument::parse( SourceFilesystem::read_file( $configuration['navigation.json'] ) ) : array(),
			isset( $configuration['fonts.json'] ) ? FontsDocument::parse( SourceFilesystem::read_file( $configuration['fonts.json'] ) ) : array(),
			$this->read_font_files( $directory )
		);
	}

	/**
	 * Lists the font files under `public/design/fonts/`.
	 *
	 * @param string $directory Source directory.
	 * @return array<string, string> Absolute path of each file, by portable path.
	 */
	private function read_font_files( string $directory ): array {
		$files = array();
		foreach ( SourceFilesystem::list_files( $directory . '/public/design/fonts' ) as $relative => $absolute ) {
			// Dotfiles such as .gitkeep keep empty directories in Git and are not fonts.
			if ( ! str_starts_with( basename( $relative ), '.' ) ) {
				$files[ FontReferences::PREFIX . $relative ] = $absolute;
			}
		}

		return $files;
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
		$files = PackageFiles::list( $directory . '/' . $path );
		PackageFiles::assert_block_theme( $files, $path );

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
	 * Parses every post, page, and custom post type file.
	 *
	 * @param string $directory Source directory.
	 * @return ContentDocument[] Documents in path order.
	 * @throws SourceException With code `unsupported_file` for unexpected files, or `invalid_file` for malformed documents.
	 */
	private function read_documents( string $directory ): array {
		$documents = array();
		foreach ( SourceFilesystem::list_files( $directory . '/content' ) as $relative => $absolute ) {
			$path = 'content/' . $relative;
			// Posts are flat; pages and hierarchical types nest to record their parents. Nothing else belongs in content/.
			if ( preg_match( '#^content/posts/([^/]+)\.html$#', $path, $match ) ) {
				list( $type, $name ) = array( ContentDocument::POST, $match[1] );
			} elseif ( preg_match( '#^content/pages/(.+)\.html$#', $path, $match ) ) {
				list( $type, $name ) = array( ContentDocument::PAGE, $match[1] );
			} elseif ( preg_match( '#^content/types/([^/]+)/(.+)\.html$#', $path, $match ) && self::is_custom_folder( $match[1] ) ) {
				list( , $type, $name ) = $match;
			} else {
				throw SourceException::create( 'unsupported_file', __( 'Only content/posts/<slug>.html, content/pages/<path>.html, and content/types/<post type>/<path>.html files are supported.', 'staticberg' ), $path );
			}
			$documents[] = ContentDocument::parse( $type, $name, SourceFilesystem::read_file( $absolute ) );
		}

		return $documents;
	}

	/**
	 * Says whether a folder under `content/types/` can hold a custom post type's items.
	 *
	 * Posts and pages have folders of their own, and documentation pages come from Markdown.
	 *
	 * @param string $folder Folder name.
	 * @return bool Whether it names another post type.
	 */
	private static function is_custom_folder( string $folder ): bool {
		return SourceFields::is_type_name( $folder ) && ! in_array( $folder, array( ContentDocument::POST, ContentDocument::PAGE, DocsPostType::NAME ), true );
	}
}
