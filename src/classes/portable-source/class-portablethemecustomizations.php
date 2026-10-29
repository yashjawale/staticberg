<?php
/**
 * Reads and validates portable block-theme customizations.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

/**
 * Validates global styles, customized templates/parts, and navigation payloads.
 */
final class PortableThemeCustomizations {
	/**
	 * Reads optional customizations beneath .staticberg.
	 *
	 * @param string $root Canonical source root.
	 * @return array<string, mixed>|null Validated customizations, or null when absent.
	 * @throws \InvalidArgumentException When files are unsafe or malformed.
	 */
	public function read( string $root ): ?array {
		$metadata = $root . DIRECTORY_SEPARATOR . '.staticberg';
		$result   = array();
		$styles   = $metadata . DIRECTORY_SEPARATOR . 'theme.json';
		if ( file_exists( $styles ) || is_link( $styles ) ) {
			$value = $this->read_json( $styles, '.staticberg/theme.json' );
			if ( array_is_list( $value ) ) {
				throw new \InvalidArgumentException( '.staticberg/theme.json must contain a JSON object.' );
			}
			$result['globalStyles'] = $value;
		}
		foreach ( array( 'templates', 'parts' ) as $collection ) {
			$directory = $metadata . DIRECTORY_SEPARATOR . $collection;
			if ( ! file_exists( $directory ) && ! is_link( $directory ) ) {
				continue;
			}
			if ( is_link( $directory ) || ! is_dir( $directory ) || ! is_readable( $directory ) ) {
				throw new \InvalidArgumentException( sprintf( '.staticberg/%s must be a readable directory without symlinks.', $collection ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Collection name is a fixed allowlisted value.
			}
			$records = array();
			foreach ( new \DirectoryIterator( $directory ) as $entry ) {
				if ( $entry->isDot() ) {
					continue;
				}
				// Filenames must be safe direct-child template/part slugs with an .html suffix.
				if ( $entry->isLink() || ! $entry->isFile() || 'html' !== $entry->getExtension() || ! preg_match( '/^[a-z0-9][a-z0-9_-]*\.html$/', $entry->getFilename() ) ) {
					throw new \InvalidArgumentException( sprintf( '.staticberg/%s may contain only safe, direct-child HTML files.', $collection ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Collection name is fixed.
				}
				$contents = file_get_contents( $entry->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a validated local source file.
				if ( ! is_string( $contents ) || '' === trim( $contents ) || 2097152 < strlen( $contents ) ) {
					throw new \InvalidArgumentException( sprintf( 'A .staticberg/%s document is empty, unreadable, or exceeds 2 MiB.', $collection ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Collection name is fixed.
				}
				$records[ substr( $entry->getFilename(), 0, -5 ) ] = $contents;
			}
			ksort( $records, SORT_STRING );
			if ( array() !== $records ) {
				$result[ $collection ] = $records;
			}
		}
		$navigation = $metadata . DIRECTORY_SEPARATOR . 'navigation.json';
		if ( file_exists( $navigation ) || is_link( $navigation ) ) {
			$result['navigation'] = $this->read_json( $navigation, '.staticberg/navigation.json' );
		}
		return array() === $result ? null : $this->validate( $result );
	}

	/**
	 * Validates a decoded customization structure.
	 *
	 * @param array<string, mixed> $customizations Candidate customizations.
	 * @return array<string, mixed> Normalized customizations.
	 * @throws \InvalidArgumentException When an unknown or malformed field is found.
	 */
	public function validate( array $customizations ): array {
		$allowed = array( 'globalStyles', 'templates', 'parts', 'navigation' );
		if ( array_diff( array_keys( $customizations ), $allowed ) ) {
			throw new \InvalidArgumentException( 'Portable theme customizations contain unsupported fields.' );
		}
		$result = array();
		if ( isset( $customizations['globalStyles'] ) ) {
			if ( ! is_array( $customizations['globalStyles'] ) || array_is_list( $customizations['globalStyles'] ) ) {
				throw new \InvalidArgumentException( 'Portable global styles must be a JSON object.' );
			}
			$result['globalStyles'] = $customizations['globalStyles'];
		}
		foreach ( array( 'templates', 'parts' ) as $collection ) {
			if ( ! isset( $customizations[ $collection ] ) ) {
				continue;
			}
			if ( ! is_array( $customizations[ $collection ] ) || array_is_list( $customizations[ $collection ] ) ) {
				throw new \InvalidArgumentException( sprintf( 'Portable %s must map safe slugs to block markup.', $collection ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Collection name is fixed.
			}
			$records = $customizations[ $collection ];
			ksort( $records, SORT_STRING );
			foreach ( $records as $slug => $markup ) {
				// Customization keys become theme file slugs, so allow only portable lowercase slug characters.
				if ( ! is_string( $slug ) || ! preg_match( '/^[a-z0-9][a-z0-9_-]*$/', $slug ) || ! is_string( $markup ) || '' === trim( $markup ) || 2097152 < strlen( $markup ) ) {
					throw new \InvalidArgumentException( sprintf( 'Portable %s entries require safe slugs and non-empty markup no larger than 2 MiB.', $collection ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Collection name is fixed.
				}
			}
			$result[ $collection ] = $records;
		}
		if ( isset( $customizations['navigation'] ) ) {
			$navigation = $customizations['navigation'];
			if ( ! is_array( $navigation ) || array_is_list( $navigation ) || array_diff( array_keys( $navigation ), array( 'formatVersion', 'menus' ) ) || 1 !== ( $navigation['formatVersion'] ?? null ) || ! isset( $navigation['menus'] ) || ! is_array( $navigation['menus'] ) || ! array_is_list( $navigation['menus'] ) ) {
				throw new \InvalidArgumentException( 'Portable navigation must contain formatVersion 1 and a menus list.' );
			}
			$ids   = array();
			$slugs = array();
			foreach ( $navigation['menus'] as $menu ) {
				if ( ! is_array( $menu ) || array_is_list( $menu ) || array_diff( array_keys( $menu ), array( 'id', 'slug', 'title', 'content' ) ) || array_diff( array( 'id', 'slug', 'title', 'content' ), array_keys( $menu ) ) ) {
					throw new \InvalidArgumentException( 'Each portable navigation menu must contain only id, slug, title, and content.' );
				}
				// Menu IDs must be RFC 4122 UUID v4 values; the adjacent slug check uses safe path characters.
				if ( ! is_string( $menu['id'] ) || ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $menu['id'] ) || ! is_string( $menu['slug'] ) || ! preg_match( '/^[a-z0-9][a-z0-9_-]*$/', $menu['slug'] ) || ! is_string( $menu['title'] ) || '' === trim( $menu['title'] ) || ! is_string( $menu['content'] ) || '' === trim( $menu['content'] ) || 2097152 < strlen( $menu['content'] ) ) {
					throw new \InvalidArgumentException( 'Portable navigation menus require a UUID, safe slug, title, and non-empty block markup no larger than 2 MiB.' );
				}
				if ( isset( $ids[ $menu['id'] ] ) || isset( $slugs[ $menu['slug'] ] ) ) {
					throw new \InvalidArgumentException( 'Portable navigation menu IDs and slugs must be unique.' );
				}
				$ids[ $menu['id'] ]     = true;
				$slugs[ $menu['slug'] ] = true;
			}
			$result['navigation'] = $navigation;
		}
		return $result;
	}

	/**
	 * Reads a bounded, regular JSON file.
	 *
	 * @param string $path Filesystem path.
	 * @param string $label Portable relative path.
	 * @return array<string, mixed> Decoded JSON object.
	 * @throws \InvalidArgumentException When the file is invalid.
	 */
	private function read_json( string $path, string $label ): array {
		if ( is_link( $path ) || ! is_file( $path ) || ! is_readable( $path ) || 2097152 < filesize( $path ) ) {
			throw new \InvalidArgumentException( sprintf( '%s must be a readable regular file without symlinks and no larger than 2 MiB.', $label ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Label is fixed by the source format.
		}
		$json = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a validated local source file.
		try {
			$value = json_decode( (string) $json, true, 512, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $exception ) {
			throw new \InvalidArgumentException( sprintf( '%s is not valid JSON.', $label ), 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve parser detail internally; diagnostics display safe wrapper text.
		}
		if ( ! is_array( $value ) ) {
			throw new \InvalidArgumentException( sprintf( '%s must contain a JSON object.', $label ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Label is fixed.
		}
		return $value;
	}
}
