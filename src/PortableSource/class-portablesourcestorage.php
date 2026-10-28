<?php
/**
 * Provides private storage for the active portable source snapshot.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

/** Keeps one validated source snapshot shared by admin and CLI workflows. */
final class PortableSourceStorage {
	/**
	 * Returns the per-install private storage directory, creating it when needed.
	 *
	 * @throws \RuntimeException When secure private storage cannot be created.
	 */
	public function root(): string {
		$base = defined( 'STATICBERG_PRIVATE_DIR' )
			? (string) STATICBERG_PRIVATE_DIR
			: dirname( untrailingslashit( ABSPATH ) ) . DIRECTORY_SEPARATOR . 'staticberg-private';
		$root = $base . DIRECTORY_SEPARATOR . 'sources' . DIRECTORY_SEPARATOR . substr( hash( 'sha256', untrailingslashit( ABSPATH ) ), 0, 20 );
		if ( ! is_dir( $root ) && ! wp_mkdir_p( $root ) ) {
			throw new \RuntimeException( 'Private portable source storage could not be created.' );
		}
		$document_root = realpath( ABSPATH );
		$storage_root  = realpath( $root );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Ensure private storage is writable before accepting source archives.
		if ( false === $document_root || false === $storage_root || is_link( $root ) || str_starts_with( $storage_root . DIRECTORY_SEPARATOR, rtrim( $document_root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR ) || ! is_writable( $storage_root ) ) {
			throw new \RuntimeException( 'Private portable source storage must be writable and outside the document root.' );
		}
		// Restrict access to the WordPress server account because the snapshot contains editable source files.
		if ( ! chmod( $storage_root, 0700 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restrict access to the private source directory outside the document root.
			throw new \RuntimeException( 'Private portable source storage permissions could not be restricted.' );
		}
		return $storage_root;
	}

	/** Returns the retained source directory, whether or not it exists. */
	public function active_directory(): string {
		return $this->root() . DIRECTORY_SEPARATOR . 'active';
	}

	/**
	 * Replaces the retained snapshot with a validated source directory.
	 *
	 * @param string $source_directory Valid portable source root.
	 * @throws \RuntimeException When private staging or publication fails.
	 */
	public function store( string $source_directory ): void {
		$source = ( new PortableSourceReader() )->read( $source_directory );
		$root   = $this->root();
		if ( realpath( $source_directory ) === realpath( $this->active_directory() ) ) {
			return;
		}
		$staging = $root . DIRECTORY_SEPARATOR . 'snapshot-' . wp_generate_uuid4();
		$archive = $root . DIRECTORY_SEPARATOR . 'snapshot-' . wp_generate_uuid4() . '.zip';
		try {
			( new PortableSourceArchive() )->create( $source_directory, $archive );
			( new PortableSourceArchive() )->extract( $archive, $staging );
			$active   = $root . DIRECTORY_SEPARATOR . 'active';
			$previous = $root . DIRECTORY_SEPARATOR . 'previous-' . wp_generate_uuid4();
			if ( is_dir( $active ) && ! rename( $active, $previous ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Rotate snapshots on the same private filesystem.
				throw new \RuntimeException( 'The prior portable source snapshot could not be rotated.' );
			}
			if ( ! rename( $staging, $active ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Publish the validated snapshot atomically on the same filesystem.
				if ( is_dir( $previous ) ) {
					rename( $previous, $active ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Restore the prior snapshot if publication fails.
				}
				throw new \RuntimeException( 'The portable source snapshot could not be published.' );
			}
			$this->remove_tree( $previous );
		} finally {
			wp_delete_file( $archive );
			$this->remove_tree( $staging );
		}
	}

	/**
	 * Removes one private staging tree without following links.
	 *
	 * @param string $path Unique private staging directory.
	 */
	private function remove_tree( string $path ): void {
		if ( ! is_dir( $path ) || is_link( $path ) ) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $entry ) {
			if ( $entry->isDir() && ! $entry->isLink() ) {
				rmdir( $entry->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this class's unique private staging tree.
			} else {
				wp_delete_file( $entry->getPathname() );
			}
		}
		rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this class's unique private staging directory.
	}
}
