<?php
/**
 * Coordinates a single-page static build independently of its caller.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Traits\Singleton;

/**
 * Renders the homepage, copies required local assets, and writes static output.
 */
final class BuildService {
	use Singleton;

	/**
	 * Builds a homepage and its local assets into a new output directory.
	 *
	 * @param string      $destination_url Published destination URL, optionally with a path prefix.
	 * @param string      $output_dir      Directory to create for the generated site; it must not exist.
	 * @param string|null $request_url     Optional reachable endpoint for the WordPress HTTP renderer.
	 * @return array{output_directory: string, asset_count: int} Build summary.
	 * @throws RenderException When rendering, collection, rewriting, or output writing fails.
	 * @throws \Throwable When an unexpected build operation fails.
	 */
	public function build( string $destination_url, string $output_dir, ?string $request_url = null ): array {
		if ( is_dir( $output_dir ) || file_exists( $output_dir ) || ! wp_mkdir_p( $output_dir ) ) {
			throw new RenderException( 'The build output path must be a new writable directory.', 14 );
		}

		try {
			$renderer    = Renderer::get_instance();
			$request_url = $renderer->get_request_url( $request_url );
			$html        = $renderer->render_homepage( $request_url );
			$assets      = AssetCollector::get_instance()->collect( $html, home_url( '/' ), $output_dir, $request_url );
			$html        = UrlRewriter::get_instance()->rewrite_html( $html, home_url( '/' ), $destination_url );

			// Build output is a private local staging tree; WP_Filesystem would require interactive credentials.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write to the private build staging directory without interactive WP_Filesystem credentials.
			if ( false === file_put_contents( trailingslashit( $output_dir ) . 'index.html', $html, LOCK_EX ) ) {
				throw new RenderException( 'The rendered homepage could not be written to static output.', 15 );
			}

			return array(
				'output_directory' => $output_dir,
				'asset_count'      => count( $assets ),
			);
		} catch ( \Throwable $exception ) {
			$this->remove_output_directory( $output_dir );
			if ( $exception instanceof RenderException ) {
				throw $exception;
			}
			// Preserve the internal cause; it is not rendered to a user here.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the internal cause for diagnostics; it is not displayed to users.
			throw new RenderException( 'The static homepage build failed.', 16, $exception );
		}
	}

	/**
	 * Removes files created by this failed build.
	 *
	 * @param string $directory Build directory.
	 */
	private function remove_output_directory( string $directory ): void {
		if ( ! is_dir( $directory ) ) {
			return;
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $directory, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $entry ) {
			if ( $entry->isDir() && ! $entry->isLink() ) {
				// Build output contains only files created by this service.
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove a directory created inside this failed build's private output tree.
				rmdir( $entry->getPathname() );
			} else {
				wp_delete_file( $entry->getPathname() );
			}
		}
		// Build output contains only files created by this service.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the private output root created by this failed build.
		rmdir( $directory );
	}
}
