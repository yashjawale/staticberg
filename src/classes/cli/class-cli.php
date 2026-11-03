<?php
/**
 * Provides the WP-CLI static export command.
 *
 * @package Staticberg
 */

namespace Staticberg\Cli;

use Staticberg\Build\BuildService;
use Staticberg\Build\RenderException;

use Staticberg\PortableSource\PortableAuthorMapper;
use Staticberg\PortableSource\PortableDependencyInstaller;
use Staticberg\PortableSource\PortableDependencyLock;
use Staticberg\PortableSource\PortableDependencyResolver;
use Staticberg\PortableSource\PortableIdMapper;
use Staticberg\PortableSource\PortablePatternsSync;
use Staticberg\PortableSource\PortableSourceArchive;
use Staticberg\PortableSource\PortableSourceExporter;
use Staticberg\PortableSource\PortableSourceImporter;
use Staticberg\PortableSource\PortableSourceReader;
use Staticberg\PortableSource\PortableSourceStorage;

use Staticberg\Traits\Singleton;

/**
 * Adapts WP-CLI arguments to the shared build service.
 */
final class CLI {
	use Singleton;

	/**
	 * Registers the export command when WP-CLI is available.
	 */
	public function init(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'staticberg build', array( $this, 'build' ) );
			\WP_CLI::add_command( 'staticberg source import', array( $this, 'import_source' ) );
			\WP_CLI::add_command( 'staticberg source remove', array( $this, 'remove_source_records' ) );
			\WP_CLI::add_command( 'staticberg source export', array( $this, 'export_source' ) );
			\WP_CLI::add_command( 'staticberg source adopt', array( $this, 'adopt_content' ) );
			\WP_CLI::add_command( 'staticberg source adopt-patterns', array( $this, 'adopt_patterns' ) );
			\WP_CLI::add_command( 'staticberg source exclude', array( $this, 'exclude_content' ) );
			\WP_CLI::add_command( 'staticberg source include', array( $this, 'include_content' ) );
			\WP_CLI::add_command( 'staticberg source author-map', array( $this, 'map_source_author' ) );
			\WP_CLI::add_command( 'staticberg source resolve', array( $this, 'resolve_source_dependencies' ) );
			\WP_CLI::add_command( 'staticberg source install', array( $this, 'install_source_dependencies' ) );
		}
	}

	/**
	 * Explicitly installs missing locked WordPress.org packages and GitHub themes without activation.
	 *
	 * ## OPTIONS
	 *
	 * --source=<path>
	 * : Portable source directory containing site.json and dependencies.lock.json.
	 *
	 * --build-environment=<id>
	 * : Exact build environment identifier that must match the lock.
	 *
	 * [--yes]
	 * : Confirm installation of missing packages. Existing packages are never replaced.
	 *
	 * ## EXAMPLES
	 *
	 *     wp staticberg source install --source=./site --build-environment=php-8.4-cli-v1 --yes
	 *
	 * @param string[]              $args Positional arguments (unused).
	 * @param array<string, string> $assoc_args Named command arguments.
	 * @throws \InvalidArgumentException When source validation or exact lock checks fail.
	 */
	public function install_source_dependencies( array $args, array $assoc_args ): void {
		$source_path       = $assoc_args['source'] ?? '';
		$build_environment = $assoc_args['build-environment'] ?? '';
		try {
			$source = ( new PortableSourceReader() )->read( $source_path );
			if ( ! isset( $source['dependencies'] ) ) {
				throw new \InvalidArgumentException( 'The source has no dependencies.lock.json file.' );
			}
			\WP_CLI::confirm( __( 'Install missing packages from this exact lock? Existing packages will not be replaced or activated; source-local themes are never installed.', 'staticberg' ), $assoc_args );
			$installed = ( new PortableDependencyInstaller() )->install_missing( $source['configuration'], $source['dependencies'], $build_environment );
		} catch ( \InvalidArgumentException | \RuntimeException $exception ) {
			\WP_CLI::error(
				sprintf(
					/* translators: %s: reason dependency installation failed. */
					__( 'Dependency installation failed: %s', 'staticberg' ),
					$exception->getMessage()
				)
			);
		}
		if ( array() === $installed ) {
			\WP_CLI::success( __( 'All locked WordPress.org packages are already installed at the exact versions.', 'staticberg' ) );
			return;
		}
		/* translators: %s: comma-separated list of installed package identifiers. */
		\WP_CLI::success( sprintf( __( 'Installed locked packages: %s', 'staticberg' ), implode( ', ', $installed ) ) );
	}

	/**
	 * Prints an exact dependency lock resolved from the current installed environment.
	 *
	 * ## OPTIONS
	 *
	 * --source=<path>
	 * : Portable source directory.
	 *
	 * --build-environment=<id>
	 * : Exact identifier for the build image/toolchain used by this workspace.
	 *
	 * ## EXAMPLES
	 *
	 *     wp staticberg source resolve --source=./site --build-environment=php-8.4-cli-v1 > dependencies.lock.json
	 *
	 * @param string[]              $args Positional arguments (unused).
	 * @param array<string, string> $assoc_args Named command arguments.
	 */
	public function resolve_source_dependencies( array $args, array $assoc_args ): void {
		$source_path       = $assoc_args['source'] ?? '';
		$build_environment = $assoc_args['build-environment'] ?? '';
		try {
			$source = ( new PortableSourceReader() )->read( $source_path );
			$lock   = ( new PortableDependencyResolver() )->resolve( $source['configuration'], $build_environment );
			\WP_CLI::line( ( new PortableDependencyLock() )->serialize( $lock ) );
		} catch ( \InvalidArgumentException | \RuntimeException $exception ) {
			\WP_CLI::error(
				sprintf(
					/* translators: %s: reason dependency lock resolution failed. */
					__( 'Dependency lock resolution failed: %s', 'staticberg' ),
					$exception->getMessage()
				)
			);
		}
	}

	/**
	 * Explicitly maps a portable author UUID to an existing WordPress user.
	 *
	 * ## OPTIONS
	 *
	 * --author=<uuid>
	 * : Stable author UUID used by source content.
	 *
	 * --user=<id>
	 * : Existing WordPress user ID.
	 *
	 * ## EXAMPLES
	 *
	 *     wp staticberg source author-map --author=UUID --user=2
	 *
	 * @param string[]              $args Positional arguments (unused).
	 * @param array<string, string> $assoc_args Named command arguments.
	 */
	public function map_source_author( array $args, array $assoc_args ): void {
		$author_id = $assoc_args['author'] ?? '';
		$user_id   = isset( $assoc_args['user'] ) ? absint( $assoc_args['user'] ) : 0;
		try {
			( new PortableAuthorMapper() )->assign( $author_id, $user_id );
		} catch ( \InvalidArgumentException | \RuntimeException $exception ) {
			\WP_CLI::error(
				sprintf(
					/* translators: %s: details about why portable author mapping failed. */
					__( 'Portable author mapping failed: %s', 'staticberg' ),
					$exception->getMessage()
				)
			);
		}
		\WP_CLI::success( __( 'Portable author mapped to the existing WordPress user.', 'staticberg' ) );
	}

	/**
	 * Permanently removes explicitly selected managed records absent from a linked source.
	 *
	 * ## OPTIONS
	 *
	 * [--source=<path>]
	 * : Portable source directory or ZIP archive after the record has been removed. Defaults to the retained snapshot and removes the selected IDs there.
	 *
	 * --ids=<ids>
	 * : Comma-separated portable UUIDs to permanently remove from WordPress.
	 *
	 * ## EXAMPLES
	 *
	 *     wp staticberg source remove --source=/path/to/updated-source --ids=UUID --yes
	 *     wp staticberg source remove --ids=UUID --yes
	 *
	 * @param string[]              $args Positional arguments (unused).
	 * @param array<string, string> $assoc_args Named command arguments.
	 * @throws \InvalidArgumentException When no retained source exists or source validation fails.
	 * @throws \RuntimeException When filesystem or WordPress removal fails.
	 */
	public function remove_source_records( array $args, array $assoc_args ): void {
		$source_path  = $assoc_args['source'] ?? '';
		$use_snapshot = '' === $source_path;
		$ids          = isset( $assoc_args['ids'] ) ? array_map( 'trim', explode( ',', $assoc_args['ids'] ) ) : array();
		if ( array() === $ids || in_array( '', $ids, true ) ) {
			\WP_CLI::error( __( 'One or more --ids are required.', 'staticberg' ) );
		}

		\WP_CLI::confirm( __( 'This permanently deletes selected managed WordPress content. Continue?', 'staticberg' ), $assoc_args );
		$temporary_root = '';
		try {
			if ( $use_snapshot ) {
				$source_path = ( new PortableSourceStorage() )->active_directory();
				if ( ! is_dir( $source_path ) ) {
					throw new \InvalidArgumentException( 'No retained portable source exists; pass --source=<path> to remove records from another source.' );
				}
			}
			if ( is_file( $source_path ) && 'zip' === strtolower( pathinfo( $source_path, PATHINFO_EXTENSION ) ) ) {
				$temporary_root = trailingslashit( sys_get_temp_dir() ) . 'staticberg-remove-' . wp_generate_uuid4();
				if ( ! wp_mkdir_p( $temporary_root ) ) {
					throw new \RuntimeException( 'A private source validation directory could not be created.' );
				}
				$source_path = $temporary_root . DIRECTORY_SEPARATOR . 'source';
				( new PortableSourceArchive() )->extract( $assoc_args['source'], $source_path );
			}
			$source = ( new PortableSourceReader() )->read( $source_path );
			if ( $use_snapshot ) {
				$remove_ids = array_fill_keys( $ids, true );
				foreach ( array( 'posts', 'pages' ) as $collection ) {
					$source[ $collection ] = array_values( array_filter( $source[ $collection ], static fn ( array $record ): bool => ! isset( $remove_ids[ $record['metadata']['id'] ] ) ) );
				}
				$temporary_root = trailingslashit( sys_get_temp_dir() ) . 'staticberg-remove-' . wp_generate_uuid4();
				if ( ! wp_mkdir_p( $temporary_root ) ) {
					throw new \RuntimeException( 'A private source removal directory could not be created.' );
				}
				$theme_path  = isset( $source['configuration']['theme']['path'] ) ? $source_path . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $source['configuration']['theme']['path'] ) : null;
				$public_path = $source_path . DIRECTORY_SEPARATOR . 'public';
				$source_copy = $temporary_root . DIRECTORY_SEPARATOR . 'source';
				( new PortableSourceWriter() )->write( $source_copy, $source, $theme_path, is_dir( $public_path ) ? $public_path : null );
				$source_path = $source_copy;
				$source      = ( new PortableSourceReader() )->read( $source_path );
			}
			$count = ( new PortableSourceImporter() )->remove_records( $source, $ids );
			try {
				( new PortableSourceStorage() )->store( $source_path );
			} catch ( \Throwable $storage_error ) {
				\WP_CLI::warning( __( 'Records were removed, but the private retained snapshot could not be refreshed.', 'staticberg' ) );
			}
		} catch ( \InvalidArgumentException | \RuntimeException $exception ) {
			\WP_CLI::error(
				sprintf(
					/* translators: %s: source removal error details. */
					__( 'Portable source removal failed: %s', 'staticberg' ),
					$exception->getMessage()
				)
			);
			return;
		} finally {
			if ( '' !== $temporary_root ) {
				$this->remove_temporary_tree( $temporary_root );
			}
		}

		\WP_CLI::success(
			sprintf(
				/* translators: %d: number of removed records. */
				_n( 'Permanently removed %d managed record.', 'Permanently removed %d managed records.', $count, 'staticberg' ),
				$count
			)
		);
	}

	/**
	 * Imports a validated source directory or ZIP into the current WordPress workspace.
	 *
	 * ## OPTIONS
	 *
	 * [--source=<path>]
	 * : Portable source directory or ZIP archive. Defaults to the retained private snapshot.
	 *
	 * [--replace]
	 * : Explicitly replace locally edited records that are already mapped to source IDs.
	 *
	 * [--setup-dependencies]
	 * : Install missing locked dependencies and activate the locked theme/plugins before import.
	 *
	 * [--build-environment=<id>]
	 * : Exact current environment identifier; required with --setup-dependencies.
	 *
	 * ## EXAMPLES
	 *
	 *     wp staticberg source import --source=/path/to/source.zip
	 *     wp staticberg source import
	 *     wp staticberg source import --source=/path/to/source.zip --replace --yes
	 *     wp staticberg source import --source=/path/to/source.zip --setup-dependencies --build-environment=php-8.4-cli-v1 --yes
	 *
	 * @param string[]              $args Positional arguments (unused).
	 * @param array<string, string> $assoc_args Named command arguments.
	 * @throws \InvalidArgumentException When no source snapshot exists or source validation fails.
	 * @throws \RuntimeException When a filesystem or WordPress source operation fails.
	 */
	public function import_source( array $args, array $assoc_args ): void {
		$source_path        = $assoc_args['source'] ?? '';
		$explicit_source    = '' !== $source_path;
		$replace_conflicts  = isset( $assoc_args['replace'] );
		$setup_dependencies = isset( $assoc_args['setup-dependencies'] );
		if ( $replace_conflicts ) {
			\WP_CLI::confirm( __( 'This replaces locally edited content only where a stable portable ID is already mapped. Unrelated content is never replaced. Continue?', 'staticberg' ), $assoc_args );
		}

		$temporary_root = '';
		try {
			$storage = new PortableSourceStorage();
			if ( ! $explicit_source ) {
				$source_path = $storage->active_directory();
				if ( ! is_dir( $source_path ) ) {
					throw new \InvalidArgumentException( 'No retained portable source exists; pass --source=<path> to import one.' );
				}
			}
			if ( is_file( $source_path ) && 'zip' === strtolower( pathinfo( $source_path, PATHINFO_EXTENSION ) ) ) {
				$temporary_root = trailingslashit( sys_get_temp_dir() ) . 'staticberg-import-' . wp_generate_uuid4();
				if ( ! wp_mkdir_p( $temporary_root ) ) {
					throw new \RuntimeException( 'A private source import directory could not be created.' );
				}
				$extracted_source = $temporary_root . DIRECTORY_SEPARATOR . 'source';
				( new PortableSourceArchive() )->extract( $source_path, $extracted_source );
				$source_path = $extracted_source;
			}

			$source = ( new PortableSourceReader() )->read( $source_path );
			if ( $setup_dependencies ) {
				$build_environment = $assoc_args['build-environment'] ?? '';
				if ( '' === $build_environment || ! isset( $source['dependencies'] ) ) {
					throw new \InvalidArgumentException( '--setup-dependencies requires dependencies.lock.json and --build-environment=<id>.' );
				}
				\WP_CLI::confirm( __( 'Install missing locked packages and activate the source theme/plugins? This may execute third-party code; existing packages will not be replaced.', 'staticberg' ), $assoc_args );
				$dependency_installer = new PortableDependencyInstaller();
				$dependency_installer->install_missing( $source['configuration'], $source['dependencies'], $build_environment, $source_path );
				$dependency_installer->activate_locked( $source['dependencies'], false );
			}
			$result = ( new PortableSourceImporter() )->import( $source, $source_path, $replace_conflicts );
			if ( $explicit_source ) {
				try {
					$storage->store( $source_path );
				} catch ( \Throwable $storage_error ) {
					\WP_CLI::warning( __( 'Import succeeded, but the private retained snapshot could not be refreshed.', 'staticberg' ) );
				}
			}
		} catch ( \InvalidArgumentException | \RuntimeException $exception ) {
			\WP_CLI::error(
				sprintf(
					/* translators: %s: source import error details. */
					__( 'Portable source import failed: %s', 'staticberg' ),
					$exception->getMessage()
				)
			);
			return;
		} finally {
			if ( '' !== $temporary_root ) {
				$this->remove_temporary_tree( $temporary_root );
			}
		}

		\WP_CLI::success(
			sprintf(
				/* translators: 1: created count, 2: updated count, 3: unchanged count. */
				__( 'Source import complete: %1$d created, %2$d updated, %3$d unchanged.', 'staticberg' ),
				$result['created'],
				$result['updated'],
				$result['unchanged']
			)
		);
	}

	/**
	 * Exports managed WordPress content into a new portable source directory.
	 *
	 * ## OPTIONS
	 *
	 * [--source=<directory>]
	 * : Existing linked portable source checkout. Defaults to the retained private snapshot.
	 *
	 * --output=<path>
	 * : New directory or .zip archive to create with the updated portable source tree.
	 *
	 * ## EXAMPLES
	 *
	 *     wp staticberg source export --source=./site --output=./site-export
	 *     wp staticberg source export --output=./site-export.zip
	 *
	 * @param string[]              $args Positional arguments (unused).
	 * @param array<string, string> $assoc_args Named command arguments.
	 * @throws \InvalidArgumentException When no source snapshot exists or source validation fails.
	 * @throws \RuntimeException When export output cannot be written.
	 */
	public function export_source( array $args, array $assoc_args ): void {
		$source_path  = $assoc_args['source'] ?? '';
		$use_snapshot = '' === $source_path;
		$output_path  = $assoc_args['output'] ?? '';
		if ( '' === $output_path ) {
			\WP_CLI::error( __( 'The --output path is required.', 'staticberg' ) );
		}

		$temporary_root = '';
		try {
			if ( '' === $source_path ) {
				$source_path = ( new PortableSourceStorage() )->active_directory();
				if ( ! is_dir( $source_path ) ) {
					throw new \InvalidArgumentException( 'No retained portable source exists; pass --source=<directory> to export a different source.' );
				}
			}
			if ( 'zip' === strtolower( pathinfo( $output_path, PATHINFO_EXTENSION ) ) ) {
				$temporary_root = trailingslashit( sys_get_temp_dir() ) . 'staticberg-export-' . wp_generate_uuid4();
				if ( ! wp_mkdir_p( $temporary_root ) ) {
					throw new \RuntimeException( 'A private source export directory could not be created.' );
				}
				$staged_source = $temporary_root . DIRECTORY_SEPARATOR . 'source';
				$result        = ( new PortableSourceExporter() )->export( $source_path, $staged_source );
				( new PortableSourceArchive() )->create( $staged_source, $output_path );
			} else {
				$result = ( new PortableSourceExporter() )->export( $source_path, $output_path );
			}
			if ( $use_snapshot ) {
				$snapshot_output = '' !== $temporary_root ? $staged_source : $output_path;
				try {
					( new PortableSourceStorage() )->store( $snapshot_output );
				} catch ( \Throwable $storage_error ) {
					\WP_CLI::warning( __( 'Export succeeded, but the private retained snapshot could not be refreshed.', 'staticberg' ) );
				}
			}
		} catch ( \InvalidArgumentException | \RuntimeException $exception ) {
			\WP_CLI::error(
				sprintf(
					/* translators: %s: source export error details. */
					__( 'Portable source export failed: %s', 'staticberg' ),
					$exception->getMessage()
				)
			);
			return;
		} finally {
			if ( '' !== $temporary_root ) {
				$this->remove_temporary_tree( $temporary_root );
			}
		}

		\WP_CLI::success(
			sprintf(
				/* translators: 1: created count, 2: updated count, 3: unchanged count. */
				__( 'Source export complete: %1$d added, %2$d updated, %3$d unchanged.', 'staticberg' ),
				$result['created'],
				$result['updated'],
				$result['unchanged']
			)
		);
	}

	/**
	 * Explicitly adopts existing published posts/pages into the linked portable source.
	 *
	 * ## OPTIONS
	 *
	 * --ids=<ids>
	 * : Comma-separated WordPress post/page IDs to adopt.
	 *
	 * ## EXAMPLES
	 *
	 *     wp staticberg source adopt --ids=12,18
	 *
	 * @param string[]              $args Positional arguments (unused).
	 * @param array<string, string> $assoc_args Named command arguments.
	 */
	public function adopt_content( array $args, array $assoc_args ): void {
		$ids = array_filter( array_map( 'absint', explode( ',', $assoc_args['ids'] ?? '' ) ) );
		if ( empty( $ids ) ) {
			\WP_CLI::error( __( 'Provide one or more comma-separated post IDs using --ids.', 'staticberg' ) );
		}
		$source_id = get_option( 'staticberg_source_identity', '' );
		if ( ! is_string( $source_id ) || ! wp_is_uuid( $source_id, 4 ) ) {
			\WP_CLI::error( __( 'Import a portable source before adopting existing content.', 'staticberg' ) );
		}

		try {
			$mapper = new PortableIdMapper();
			foreach ( array_unique( $ids ) as $post_id ) {
				$mapper->get_or_create( $post_id );
			}
		} catch ( \InvalidArgumentException | \RuntimeException $exception ) {
			\WP_CLI::error(
				sprintf(
					/* translators: %s: adoption error details. */
					__( 'Content adoption failed: %s', 'staticberg' ),
					$exception->getMessage()
				)
			);
			return;
		}

		\WP_CLI::success(
			sprintf(
				/* translators: %d: number of adopted posts/pages. */
				_n( 'Adopted %d published item.', 'Adopted %d published items.', count( array_unique( $ids ) ), 'staticberg' ),
				count( array_unique( $ids ) )
			)
		);
	}

	/**
	 * Explicitly adopts existing published wp_block patterns into portable source.
	 *
	 * ## OPTIONS
	 *
	 * --ids=<ids>
	 * : Comma-separated WordPress pattern post IDs to adopt. Include unlinked patterns they reference.
	 *
	 * ## EXAMPLES
	 *
	 *     wp staticberg source adopt-patterns --ids=42,43
	 *
	 * @param string[]              $args Positional arguments (unused).
	 * @param array<string, string> $assoc_args Named command arguments.
	 */
	public function adopt_patterns( array $args, array $assoc_args ): void {
		$ids = array_filter( array_map( 'absint', explode( ',', $assoc_args['ids'] ?? '' ) ) );
		if ( empty( $ids ) ) {
			\WP_CLI::error( __( 'Provide one or more comma-separated pattern IDs using --ids.', 'staticberg' ) );
		}
		$source_id = get_option( 'staticberg_source_identity', '' );
		if ( ! is_string( $source_id ) || ! wp_is_uuid( $source_id, 4 ) ) {
			\WP_CLI::error( __( 'Import a portable source before adopting existing patterns.', 'staticberg' ) );
		}
		try {
			$mapping = ( new PortablePatternsSync() )->adopt_patterns( $ids );
		} catch ( \InvalidArgumentException | \RuntimeException $exception ) {
			\WP_CLI::error(
				sprintf(
					/* translators: %s: pattern adoption error details. */
					__( 'Pattern adoption failed: %s', 'staticberg' ),
					$exception->getMessage()
				)
			);
			return;
		}
		\WP_CLI::success(
			sprintf(
				/* translators: %d: number of adopted patterns. */
				_n( 'Adopted %d published pattern.', 'Adopted %d published patterns.', count( $mapping ), 'staticberg' ),
				count( $mapping )
			)
		);
	}

	/**
	 * Explicitly opts published posts/pages out of automatic source export.
	 *
	 * ## OPTIONS
	 *
	 * --ids=<ids>
	 * : Comma-separated WordPress post/page IDs.
	 *
	 * @param string[]              $args Positional arguments (unused).
	 * @param array<string, string> $assoc_args Named command arguments.
	 */
	public function exclude_content( array $args, array $assoc_args ): void {
		$this->set_content_exclusion( $assoc_args, true );
	}

	/**
	 * Removes an explicit source-export exclusion from posts/pages.
	 *
	 * ## OPTIONS
	 *
	 * --ids=<ids>
	 * : Comma-separated WordPress post/page IDs.
	 *
	 * @param string[]              $args Positional arguments (unused).
	 * @param array<string, string> $assoc_args Named command arguments.
	 */
	public function include_content( array $args, array $assoc_args ): void {
		$this->set_content_exclusion( $assoc_args, false );
	}

	/**
	 * Applies an explicit per-item source export inclusion choice.
	 *
	 * @param array<string, string> $assoc_args Named command arguments.
	 * @param bool                  $excluded Whether to exclude matching items.
	 */
	private function set_content_exclusion( array $assoc_args, bool $excluded ): void {
		$ids = array_unique( array_filter( array_map( 'absint', explode( ',', $assoc_args['ids'] ?? '' ) ) ) );
		if ( empty( $ids ) ) {
			\WP_CLI::error( __( 'Provide one or more comma-separated post IDs using --ids.', 'staticberg' ) );
		}

		try {
			$mapper = new PortableIdMapper();
			foreach ( $ids as $post_id ) {
				$mapper->set_export_excluded( $post_id, $excluded );
			}
		} catch ( \InvalidArgumentException | \RuntimeException $exception ) {
			\WP_CLI::error(
				sprintf(
					/* translators: %s: content export-control error details. */
					__( 'The source export setting could not be changed: %s', 'staticberg' ),
					$exception->getMessage()
				)
			);
			return;
		}

		if ( $excluded ) {
			/* translators: %d: number of posts/pages excluded from source export. */
			$message = _n( 'Excluded %d item from source export.', 'Excluded %d items from source export.', count( $ids ), 'staticberg' );
		} else {
			/* translators: %d: number of posts/pages included in source export. */
			$message = _n( 'Included %d item in source export.', 'Included %d items in source export.', count( $ids ), 'staticberg' );
		}
		\WP_CLI::success( sprintf( $message, count( $ids ) ) );
	}

	/**
	 * Removes only a temporary directory created by this CLI import invocation.
	 *
	 * @param string $path Unique private temporary import root.
	 */
	private function remove_temporary_tree( string $path ): void {
		if ( ! is_dir( $path ) || is_link( $path ) ) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $entry ) {
			if ( $entry->isDir() && ! $entry->isLink() ) {
				rmdir( $entry->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only directories beneath this invocation's private import root.
			} else {
				wp_delete_file( $entry->getPathname() );
			}
		}
		rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove this invocation's private import root.
	}

	/**
	 * Builds the static site into a new directory.
	 *
	 * ## OPTIONS
	 *
	 * --destination=<url>
	 * : Public destination URL, optionally with a project path prefix.
	 *
	 * --output=<directory>
	 * : New output directory. It must not already exist.
	 *
	 * [--request-url=<url>]
	 * : Optional reachable WordPress endpoint for HTTP rendering.
	 *
	 * ## EXAMPLES
	 *
	 *     wp staticberg build --destination=https://example.org/project/ --output=/tmp/staticberg-site
	 *
	 * @param string[]              $args Positional arguments (unused).
	 * @param array<string, string> $assoc_args Named command arguments.
	 */
	public function build( array $args, array $assoc_args ): void {
		$destination_url = $assoc_args['destination'] ?? '';
		$output_dir      = $assoc_args['output'] ?? '';
		$request_url     = $assoc_args['request-url'] ?? null;
		if ( '' === $destination_url || '' === $output_dir ) {
			\WP_CLI::error( __( 'Both --destination and --output are required.', 'staticberg' ) );
		}

		try {
			$result = BuildService::get_instance()->build( $destination_url, $output_dir, $request_url );
		} catch ( RenderException $exception ) {
			\WP_CLI::error( $exception->getMessage() );
			return;
		}

		\WP_CLI::success(
			sprintf(
				/* translators: 1: number of routes, 2: output directory. */
				__( 'Exported %1$d routes to %2$s.', 'staticberg' ),
				$result['route_count'],
				$result['output_directory']
			)
		);
	}
}
