<?php
/**
 * Provides the WP-CLI static export command.
 *
 * @package Staticberg
 */

namespace Staticberg;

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
			\WP_CLI::add_command( 'staticberg source export', array( $this, 'export_source' ) );
			\WP_CLI::add_command( 'staticberg source adopt', array( $this, 'adopt_content' ) );
		}
	}

	/**
	 * Imports a validated source directory or ZIP into the current WordPress workspace.
	 *
	 * ## OPTIONS
	 *
	 * --source=<path>
	 * : Portable source directory or ZIP archive.
	 *
	 * ## EXAMPLES
	 *
	 *     wp staticberg source import --source=/path/to/source.zip
	 *
	 * @param string[]              $args Positional arguments (unused).
	 * @param array<string, string> $assoc_args Named command arguments.
	 * @throws \RuntimeException When a filesystem or WordPress source operation fails.
	 */
	public function import_source( array $args, array $assoc_args ): void {
		$source_path = $assoc_args['source'] ?? '';
		if ( '' === $source_path ) {
			\WP_CLI::error( __( 'The --source path is required.', 'staticberg' ) );
		}

		$temporary_root = '';
		try {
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
			$result = ( new PortableSourceImporter() )->import( $source );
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
	 * --source=<directory>
	 * : Existing linked portable source checkout.
	 *
	 * --output=<directory>
	 * : New directory to create with the updated portable source tree.
	 *
	 * ## EXAMPLES
	 *
	 *     wp staticberg source export --source=./site --output=./site-export
	 *
	 * @param string[]              $args Positional arguments (unused).
	 * @param array<string, string> $assoc_args Named command arguments.
	 * @throws \InvalidArgumentException When source edits conflict or a path is invalid.
	 * @throws \RuntimeException When export output cannot be written.
	 */
	public function export_source( array $args, array $assoc_args ): void {
		$source_path = $assoc_args['source'] ?? '';
		$output_path = $assoc_args['output'] ?? '';
		if ( '' === $source_path || '' === $output_path ) {
			\WP_CLI::error( __( 'Both --source and --output are required.', 'staticberg' ) );
		}

		try {
			$result = ( new PortableSourceExporter() )->export( $source_path, $output_path );
		} catch ( \InvalidArgumentException | \RuntimeException $exception ) {
			\WP_CLI::error(
				sprintf(
					/* translators: %s: source export error details. */
					__( 'Portable source export failed: %s', 'staticberg' ),
					$exception->getMessage()
				)
			);
			return;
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
