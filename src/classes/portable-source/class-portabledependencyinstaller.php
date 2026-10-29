<?php
/**
 * Installs missing WordPress.org dependencies explicitly from an exact lock.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

use Staticberg\Cli\CLI;
use Staticberg\Plugin\Plugin;

/**
 * Installs exact missing dependencies without replacing or activating existing packages.
 */
final class PortableDependencyInstaller {
	/**
	 * Installs missing exact locked packages from supported sources.
	 *
	 * @param array<string, mixed> $configuration Source configuration.
	 * @param array<string, mixed> $lock Validated dependency lock.
	 * @param string|null          $build_environment Current exact build environment identifier, when independently known.
	 * @param string|null          $source_directory Validated source root for an optional source-local theme.
	 * @return list<string> Installed dependency identifiers.
	 * @throws \InvalidArgumentException When the environment, source, or lock is incompatible.
	 * @throws \RuntimeException When an exact package cannot be downloaded or installed.
	 * @throws \Throwable When a failed package operation triggers rollback.
	 */
	public function install_missing( array $configuration, array $lock, ?string $build_environment, ?string $source_directory = null ): array {
		$lock = ( new PortableDependencyLock() )->validate( $lock );
		$this->assert_environment( $lock, $build_environment );
		$theme_request   = $configuration['theme'] ?? array();
		$is_github_theme = isset( $theme_request['repository'] );
		$is_local_theme  = isset( $theme_request['path'] ) && null !== $source_directory;
		// GitHub theme installs must already be pinned to a complete immutable commit SHA.
		if ( $is_github_theme && ( ! isset( $lock['theme']['commit'] ) || ! preg_match( '/^[0-9a-f]{40}$/', $lock['theme']['commit'] ) ) ) {
			throw new \InvalidArgumentException( 'A GitHub theme requires a full locked commit SHA; run source resolve before installing.' );
		}
		if ( ! $is_github_theme && isset( $theme_request['slug'] ) && ! isset( $lock['theme'] ) ) {
			throw new \InvalidArgumentException( 'The WordPress.org theme is missing from dependencies.lock.json.' );
		}
		if ( ! $is_github_theme && isset( $theme_request['slug'], $lock['theme']['slug'] ) && $theme_request['slug'] !== $lock['theme']['slug'] ) {
			throw new \InvalidArgumentException( 'The locked theme does not match the source theme declaration.' );
		}
		if ( $is_local_theme && ( ! isset( $lock['theme']['slug'], $lock['theme']['version'] ) || ! preg_match( '/^[a-z0-9][a-z0-9-]*$/', $lock['theme']['slug'] ) ) ) {
			throw new \InvalidArgumentException( 'A source-local theme requires a valid locked slug and exact version.' );
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! class_exists( '\Plugin_Upgrader' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
		$plugins   = get_plugins();
		$installed = array();
		$packages  = array();
		foreach ( $lock['plugins'] as $plugin ) {
			$current = $this->installed_plugin( $plugins, $plugin['slug'] );
			if ( null !== $current ) {
				if ( $plugin['version'] !== $current ) {
					throw new \InvalidArgumentException( sprintf( 'Plugin "%s" is installed at version %s, but the source lock requires %s; no installed plugin is replaced.', $plugin['slug'], $current, $plugin['version'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Slug/version values are validated and used only for diagnostics.
				}
				continue;
			}
			$packages[] = array(
				'type'    => 'plugin',
				'slug'    => $plugin['slug'],
				'version' => $plugin['version'],
				'url'     => $this->package_url( 'plugin', $plugin['slug'], $plugin['version'] ),
			);
		}
		if ( $is_github_theme ) {
			$theme_lock = $lock['theme'] ?? array();
			// The theme lock slug must be a safe WordPress directory name.
			if ( ! preg_match( '/^[a-z0-9][a-z0-9-]*$/', (string) ( $theme_lock['slug'] ?? '' ) ) || ! isset( $theme_lock['version'] ) ) {
				throw new \InvalidArgumentException( 'The GitHub theme lock requires the installed theme slug and exact version.' );
			}
			$themes = wp_get_themes();
			if ( isset( $themes[ $theme_lock['slug'] ] ) ) {
				if ( $theme_lock['version'] !== (string) $themes[ $theme_lock['slug'] ]->get( 'Version' ) ) {
					throw new \InvalidArgumentException( 'The GitHub theme slug is already installed at a different version; it will not be replaced.' );
				}
			} else {
				$packages[] = array(
					'type'    => 'github-theme',
					'slug'    => $theme_lock['slug'],
					'version' => $theme_lock['version'],
					'commit'  => $theme_lock['commit'],
				);
			}
		} elseif ( isset( $theme_request['slug'] ) ) {
			$theme_lock = $lock['theme'];
			$themes     = wp_get_themes();
			if ( isset( $themes[ $theme_lock['slug'] ] ) ) {
				if ( $theme_lock['version'] !== (string) $themes[ $theme_lock['slug'] ]->get( 'Version' ) ) {
					throw new \InvalidArgumentException( sprintf( 'Theme "%s" is installed at a different version; no installed theme is replaced.', $theme_lock['slug'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Slug is validated and used only for diagnostics.
				}
			} else {
				$packages[] = array(
					'type'    => 'theme',
					'slug'    => $theme_lock['slug'],
					'version' => $theme_lock['version'],
					'url'     => $this->package_url( 'theme', $theme_lock['slug'], $theme_lock['version'] ),
				);
			}
		} elseif ( $is_local_theme ) {
			$theme_lock = $lock['theme'];
			$themes     = wp_get_themes();
			if ( isset( $themes[ $theme_lock['slug'] ] ) ) {
				if ( $theme_lock['version'] !== (string) $themes[ $theme_lock['slug'] ]->get( 'Version' ) ) {
					throw new \InvalidArgumentException( 'The source-local theme slug is installed at a different version; it will not be replaced.' );
				}
			} else {
				$packages[] = array(
					'type'    => 'source-theme',
					'slug'    => $theme_lock['slug'],
					'version' => $theme_lock['version'],
				);
			}
		}
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! WP_Filesystem() ) {
			throw new \RuntimeException( 'WordPress could not initialize its filesystem for dependency installation.' );
		}
		$downloads     = array();
		$created_paths = array();
		try {
			foreach ( $packages as $package ) {
				if ( in_array( $package['type'], array( 'github-theme', 'source-theme' ), true ) ) {
					continue;
				}
				$download = download_url( $package['url'], 60 );
				if ( is_wp_error( $download ) ) {
					throw new \RuntimeException( 'A locked WordPress.org package could not be downloaded: ' . $download->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal download diagnostic is escaped at WP-CLI boundary.
				}
				$downloads[] = array_merge( $package, array( 'file' => $download ) );
			}
			foreach ( $downloads as $download ) {
				$package_root = 'plugin' === $download['type'] ? WP_PLUGIN_DIR : get_theme_root();
				$target_path  = trailingslashit( $package_root ) . $download['slug'];
				if ( file_exists( $target_path ) || is_link( $target_path ) ) {
					throw new \InvalidArgumentException( sprintf( 'The destination for %s "%s" already exists and will not be replaced.', $download['type'], $download['slug'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Type and slug are constrained lock values.
				}
				$created_paths[] = $target_path;
				$skin            = new \Automatic_Upgrader_Skin();
				if ( 'plugin' === $download['type'] ) {
					$upgrader = new \Plugin_Upgrader( $skin );
				} else {
					$upgrader = new \Theme_Upgrader( $skin );
				}
				$result = $upgrader->install( $download['file'] );
				if ( is_wp_error( $result ) || ! $result ) {
					$message = is_wp_error( $result ) ? $result->get_error_message() : 'WordPress returned an unsuccessful install result.';
					throw new \RuntimeException( sprintf( 'Locked %s "%s" version %s could not be installed: %s', $download['type'], $download['slug'], $download['version'], $message ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WordPress upgrader diagnostics are escaped by the WP-CLI boundary.
				}
				if ( 'plugin' === $download['type'] ) {
					wp_clean_plugins_cache( true );
					$actual_version = $this->installed_plugin( get_plugins(), $download['slug'] );
				} else {
					wp_clean_themes_cache();
					$installed_themes = wp_get_themes();
					$actual_version   = isset( $installed_themes[ $download['slug'] ] ) ? (string) $installed_themes[ $download['slug'] ]->get( 'Version' ) : null;
				}
				if ( $actual_version !== $download['version'] ) {
					throw new \RuntimeException( sprintf( 'The installed %s "%s" did not match its locked version %s.', $download['type'], $download['slug'], $download['version'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Values originate from validated lock entries.
				}
				$installed[] = $download['type'] . ':' . $download['slug'] . '@' . $download['version'];
			}
			foreach ( $packages as $package ) {
				if ( 'github-theme' !== $package['type'] ) {
					continue;
				}
				$this->install_github_theme( $theme_request, $package );
				$installed[] = 'github-theme:' . $package['slug'] . '@' . $package['commit'];
			}
			foreach ( $packages as $package ) {
				if ( 'source-theme' !== $package['type'] ) {
					continue;
				}
				$this->install_source_theme( (string) $source_directory, (string) $theme_request['path'], $package );
				$installed[] = 'source-theme:' . $package['slug'] . '@' . $package['version'];
			}
		} catch ( \Throwable $exception ) {
			if ( ! $this->rollback_created_packages( $created_paths ) ) {
				throw new \RuntimeException( 'Dependency installation failed and one or more newly created package directories could not be rolled back.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the underlying installer failure for internal diagnostics.
			}
			throw $exception;
		} finally {
			foreach ( $downloads as $download ) {
				if ( is_file( $download['file'] ) ) {
					wp_delete_file( $download['file'] );
				}
			}
		}
		return $installed;
	}

	/**
	 * Activates the exact theme and plugins declared by a validated dependency lock.
	 *
	 * @param array<string, mixed> $lock Validated dependency lock.
	 * @param bool                 $enforce_capabilities Require WordPress capabilities in web requests; WP-CLI is already an explicit operator action.
	 * @return list<string> Activated dependency identifiers.
	 * @throws \InvalidArgumentException When a locked package is missing or has a different version.
	 * @throws \RuntimeException When WordPress cannot activate a package.
	 */
	public function activate_locked( array $lock, bool $enforce_capabilities = true ): array {
		$lock = ( new PortableDependencyLock() )->validate( $lock );
		if ( ! isset( $lock['theme']['slug'], $lock['theme']['version'] ) ) {
			throw new \InvalidArgumentException( 'Dependency activation requires an exact locked theme.' );
		}
		$activated = array();
		$themes    = wp_get_themes();
		$theme     = $lock['theme'];
		if ( ! isset( $themes[ $theme['slug'] ] ) || $theme['version'] !== (string) $themes[ $theme['slug'] ]->get( 'Version' ) ) {
			throw new \InvalidArgumentException( 'The exact locked theme must be installed before activation.' );
		}
		if ( get_stylesheet() !== $theme['slug'] ) {
			if ( $enforce_capabilities && ! current_user_can( 'switch_themes' ) ) {
				throw new \RuntimeException( 'The current user cannot activate the locked theme.' );
			}
			switch_theme( $theme['slug'] );
			if ( get_stylesheet() !== $theme['slug'] ) {
				throw new \RuntimeException( 'WordPress could not activate the locked theme.' );
			}
			$activated[] = 'theme:' . $theme['slug'];
		}

		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = get_plugins();
		foreach ( $lock['plugins'] as $plugin ) {
			$file = null;
			foreach ( $plugins as $plugin_file => $headers ) {
				$directory      = dirname( $plugin_file );
				$installed_slug = '.' === $directory ? pathinfo( $plugin_file, PATHINFO_FILENAME ) : basename( $directory );
				if ( $installed_slug === $plugin['slug'] ) {
					if ( '' === (string) ( $headers['Version'] ?? '' ) || $plugin['version'] !== (string) $headers['Version'] ) {
						throw new \InvalidArgumentException( sprintf( 'Plugin "%s" does not match its exact locked version.', $plugin['slug'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Slug/version values are validated lock fields.
					}
					$file = $plugin_file;
					break;
				}
			}
			if ( null === $file ) {
				throw new \InvalidArgumentException( sprintf( 'Locked plugin "%s" is not installed.', $plugin['slug'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Slug is validated lock data.
			}
			if ( is_plugin_active( $file ) || ( function_exists( 'is_plugin_active_for_network' ) && is_plugin_active_for_network( $file ) ) ) {
				continue;
			}
			if ( $enforce_capabilities && ! current_user_can( 'activate_plugins' ) ) {
				throw new \RuntimeException( 'The current user cannot activate the locked plugins.' );
			}
			$result = activate_plugin( $file );
			if ( is_wp_error( $result ) ) {
				throw new \RuntimeException( 'WordPress could not activate a locked plugin: ' . $result->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WordPress activation error is shown only through trusted admin diagnostics.
			}
			$activated[] = 'plugin:' . $plugin['slug'];
		}
		return $activated;
	}

	/**
	 * Installs a validated source-local theme into a new WordPress theme directory.
	 *
	 * @param string                $source_directory Validated source root.
	 * @param string                $theme_path Safe source-relative theme path.
	 * @param array<string, string> $package Exact locked theme identity.
	 * @throws \RuntimeException When the theme cannot be copied or verified.
	 */
	private function install_source_theme( string $source_directory, string $theme_path, array $package ): void {
		$source_theme = realpath( $source_directory . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $theme_path ) );
		$source_root  = realpath( $source_directory );
		if ( false === $source_theme || false === $source_root || ! str_starts_with( $source_theme, rtrim( $source_root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR ) || ! is_file( $source_theme . '/style.css' ) || ! is_file( $source_theme . '/templates/index.html' ) ) {
			throw new \RuntimeException( 'The source-local theme is missing or invalid.' );
		}
		$headers = get_file_data( $source_theme . '/style.css', array( 'Version' => 'Version' ), 'theme' );
		if ( ! is_string( $headers['Version'] ?? null ) || $headers['Version'] !== $package['version'] ) {
			throw new \RuntimeException( 'The source-local theme version does not match dependencies.lock.json.' );
		}
		$destination = trailingslashit( get_theme_root() ) . $package['slug'];
		if ( file_exists( $destination ) || is_link( $destination ) ) {
			throw new \RuntimeException( 'The source-local theme destination exists and will not be replaced.' );
		}
		if ( ! wp_mkdir_p( $destination ) ) {
			throw new \RuntimeException( 'The source-local theme directory could not be created.' );
		}
		$copy_result = copy_dir( $source_theme, $destination );
		if ( is_wp_error( $copy_result ) || ! $copy_result ) {
			$this->rollback_created_packages( array( $destination ) );
			throw new \RuntimeException( 'The source-local theme files could not be installed.' );
		}
		wp_clean_themes_cache();
	}

	/**
	 * Removes only dependency directories absent before this install operation.
	 *
	 * @param string[] $paths Package paths reserved by the current install attempt.
	 * @return bool Whether every created directory was removed.
	 */
	private function rollback_created_packages( array $paths ): bool {
		global $wp_filesystem;
		if ( ! is_object( $wp_filesystem ) || ! method_exists( $wp_filesystem, 'delete' ) ) {
			return array() === $paths;
		}
		$success = true;
		foreach ( array_reverse( $paths ) as $path ) {
			if ( is_link( $path ) || ( is_dir( $path ) && ! str_contains( $path, '..' ) ) ) {
				if ( ! $wp_filesystem->delete( $path, true ) && ( file_exists( $path ) || is_link( $path ) ) ) {
					$success = false;
				}
			}
		}
		wp_clean_plugins_cache( true );
		wp_clean_themes_cache();
		return $success;
	}

	/**
	 * Stages a locked GitHub theme commit into a new, validated theme directory.
	 *
	 * @param array<string, mixed>  $request Portable theme declaration.
	 * @param array<string, string> $package Resolved theme lock entry.
	 * @throws \RuntimeException When archive or filesystem processing fails.
	 * @throws \Throwable When an unexpected processing exception is rethrown after cleanup.
	 */
	private function install_github_theme( array $request, array $package ): void {
		$github = new GitHubRepository();
		$file   = download_url( $github->archive_url( (string) $request['repository'], $package['commit'] ), 120 );
		if ( is_wp_error( $file ) ) {
			throw new \RuntimeException( 'The locked GitHub theme archive could not be downloaded.' );
		}
		$temporary = wp_tempnam( 'staticberg-github-theme-' );
		if ( ! is_string( $temporary ) ) {
			wp_delete_file( $file );
			throw new \RuntimeException( 'A temporary location for GitHub theme validation could not be created.' );
		}
		wp_delete_file( $temporary );
		if ( ! wp_mkdir_p( $temporary ) ) {
			wp_delete_file( $file );
			throw new \RuntimeException( 'A temporary directory for GitHub theme validation could not be created.' );
		}
		$destination = trailingslashit( get_theme_root() ) . $package['slug'];
		$created     = false;
		try {
			$this->extract_github_theme( $file, $temporary, (string) ( $request['subdirectory'] ?? '' ) );
			$style_file = trailingslashit( $temporary ) . 'style.css';
			$headers    = get_file_data( $style_file, array( 'Version' => 'Version' ), 'theme' );
			if ( ! is_string( $headers['Version'] ?? null ) || $headers['Version'] !== $package['version'] ) {
				throw new \RuntimeException( 'GitHub theme style.css version does not match dependencies.lock.json.' );
			}
			if ( file_exists( $destination ) || is_link( $destination ) ) {
				throw new \RuntimeException( 'The locked GitHub theme destination exists and will not be replaced.' );
			}
			if ( ! wp_mkdir_p( $destination ) ) {
				throw new \RuntimeException( 'The locked GitHub theme directory could not be created.' );
			}
			$created     = true;
			$copy_result = copy_dir( $temporary, $destination );
			if ( is_wp_error( $copy_result ) || ! $copy_result ) {
				throw new \RuntimeException( 'The locked GitHub theme files could not be copied into WordPress.' );
			}
			wp_clean_themes_cache();
			$themes = wp_get_themes();
			if ( ! isset( $themes[ $package['slug'] ] ) || (string) $themes[ $package['slug'] ]->get( 'Version' ) !== $package['version'] ) {
				throw new \RuntimeException( 'The installed GitHub theme did not match its locked slug and version.' );
			}
		} catch ( \Throwable $exception ) {
			if ( $created && is_dir( $destination ) && ! is_link( $destination ) ) {
				$this->remove_tree( $destination );
			}
			throw $exception;
		} finally {
			wp_delete_file( $file );
			$this->remove_tree( $temporary );
		}
	}

	/**
	 * Safely copies regular files beneath the requested theme subdirectory from a ZIP.
	 *
	 * @param string $archive GitHub ZIP file.
	 * @param string $destination Fresh private staging directory.
	 * @param string $subdirectory Declared theme root within the repository.
	 * @throws \RuntimeException When a path, link, or root layout is unsafe.
	 */
	private function extract_github_theme( string $archive, string $destination, string $subdirectory ): void {
		// Reject absolute, traversing, or Windows-style theme subdirectories before opening the archive.
		if ( '' !== $subdirectory && ( str_starts_with( $subdirectory, '/' ) || preg_match( '#(?:^|/)\.\.?(/|$)|//|[\\\\:]#', $subdirectory ) ) ) {
			throw new \RuntimeException( 'The declared GitHub theme subdirectory is unsafe.' );
		}
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $archive ) ) {
			throw new \RuntimeException( 'The GitHub theme archive is not a valid ZIP file.' );
		}
		$root               = null;
		$total_uncompressed = 0;
		if ( 0 === $zip->numFiles || 10000 < $zip->numFiles ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive exposes numFiles as a PHP extension property.
			$zip->close();
			throw new \RuntimeException( 'The GitHub theme archive has an unsupported number of entries.' );
		}
		try {
			for ( $index = 0; $index < $zip->numFiles; $index++ ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive exposes numFiles as a PHP extension property.
				$name = $zip->getNameIndex( $index );
				// Reject traversal, duplicate separators, Windows separators, and control bytes in each archive entry.
				if ( ! is_string( $name ) || str_starts_with( $name, '/' ) || preg_match( '#(?:^|/)\.\.?(/|$)|//|[\\\\:]|[\x00-\x1f]#', $name ) ) {
					throw new \RuntimeException( 'The GitHub theme archive contains an unsafe path.' );
				}
				$os         = 0;
				$attributes = 0;
				if ( $zip->getExternalAttributesIndex( $index, $os, $attributes ) && 3 === $os && 0120000 === ( ( $attributes >> 16 ) & 0170000 ) ) {
					throw new \RuntimeException( 'The GitHub theme archive contains a symbolic link.' );
				}
				if ( str_ends_with( $name, '/' ) ) {
					continue;
				}
				$total_uncompressed += (int) ( $zip->statIndex( $index )['size'] ?? 0 );
				if ( 250 * 1024 * 1024 < $total_uncompressed ) {
					throw new \RuntimeException( 'The GitHub theme archive exceeds the supported uncompressed size.' );
				}
				$segments   = explode( '/', $name );
				$entry_root = array_shift( $segments );
				if ( null === $root ) {
					$root = $entry_root;
				} elseif ( $root !== $entry_root ) {
					throw new \RuntimeException( 'The GitHub theme archive has multiple top-level roots.' );
				}
				$relative = implode( '/', $segments );
				$prefix   = '' === $subdirectory ? '' : trim( $subdirectory, '/' ) . '/';
				if ( ! str_starts_with( $relative, $prefix ) ) {
					continue;
				}
				$relative = substr( $relative, strlen( $prefix ) );
				if ( '' === $relative ) {
					continue;
				}
				$target = trailingslashit( $destination ) . $relative;
				if ( ! wp_mkdir_p( dirname( $target ) ) ) {
					throw new \RuntimeException( 'A GitHub theme directory could not be staged.' );
				}
				$contents = $zip->getFromIndex( $index );
				if ( ! is_string( $contents ) || false === file_put_contents( $target, $contents, LOCK_EX ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Stage only validated regular ZIP entries in a private temporary directory.
					throw new \RuntimeException( 'A GitHub theme file could not be staged.' );
				}
			}
		} finally {
			$zip->close();
		}
		if ( ! is_file( trailingslashit( $destination ) . 'style.css' ) ) {
			throw new \RuntimeException( 'The declared GitHub theme subdirectory does not contain a root style.css.' );
		}
	}

	/**
	 * Removes a private tree created by this installer, without following symlinks.
	 *
	 * @param string $path Tree path.
	 */
	private function remove_tree( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			wp_delete_file( $path );
			return;
		}
		if ( ! is_dir( $path ) ) {
			return;
		}
		$entries = scandir( $path );
		if ( ! is_array( $entries ) ) {
			return;
		}
		foreach ( $entries as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				$this->remove_tree( trailingslashit( $path ) . $entry );
			}
		}
		rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only the private temporary tree created by this installer.
	}

	/**
	 * Ensures core/toolchain versions match before installing packages.
	 *
	 * @param array<string, mixed> $lock Validated lock.
	 * @param string|null          $build_environment Current environment identifier, or null when the caller cannot independently identify it.
	 * @throws \InvalidArgumentException When this runtime is not the locked runtime.
	 */
	private function assert_environment( array $lock, ?string $build_environment ): void {
		if ( ! hash_equals( $lock['wordpressVersion'], (string) get_bloginfo( 'version' ) ) || ! hash_equals( $lock['phpVersion'], PHP_VERSION ) || ! hash_equals( $lock['staticbergVersion'], $this->staticberg_version() ) || ( null !== $build_environment && ! hash_equals( $lock['buildEnvironment'], $build_environment ) ) ) {
			throw new \InvalidArgumentException( 'WordPress, PHP, Staticberg, or build environment does not match the exact dependency lock.' );
		}
	}

	/**
	 * Finds an installed plugin's exact version by portable slug.
	 *
	 * @param array<string, array<string, mixed>> $plugins Installed plugin headers.
	 * @param string                              $slug Portable plugin slug.
	 * @return string|null Installed version or null.
	 */
	private function installed_plugin( array $plugins, string $slug ): ?string {
		foreach ( $plugins as $file => $headers ) {
			$directory      = dirname( $file );
			$installed_slug = '.' === $directory ? pathinfo( $file, PATHINFO_FILENAME ) : basename( $directory );
			if ( $installed_slug === $slug ) {
				return (string) ( $headers['Version'] ?? '' );
			}
		}
		return null;
	}

	/**
	 * Builds an HTTPS WordPress.org package URL from validated slug/version values.
	 *
	 * @param string $type Package type.
	 * @param string $slug Validated directory slug.
	 * @param string $version Exact locked version.
	 * @return string Package URL.
	 */
	private function package_url( string $type, string $slug, string $version ): string {
		return sprintf( 'https://downloads.wordpress.org/%s/%s.%s.zip', $type, rawurlencode( $slug ), rawurlencode( $version ) );
	}

	/**
	 * Reads this plugin's version from its main file header.
	 *
	 * @return string Staticberg version.
	 */
	private function staticberg_version(): string {
		$file   = dirname( __DIR__, 3 ) . '/staticberg.php';
		$header = get_file_data( $file, array( 'Version' => 'Version' ), 'plugin' );
		return (string) ( $header['Version'] ?? '' );
	}
}
