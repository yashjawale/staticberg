<?php
/**
 * Installs missing WordPress.org dependencies explicitly from an exact lock.
 *
 * @package Staticberg
 */

namespace Staticberg;

/**
 * Never runs during import and never replaces or activates an installed dependency.
 */
final class PortableDependencyInstaller {
	/**
	 * Installs missing exact WordPress.org plugin/theme packages from a validated lock.
	 *
	 * @param array<string, mixed> $configuration Source configuration.
	 * @param array<string, mixed> $lock Validated dependency lock.
	 * @param string               $build_environment Current exact build environment identifier.
	 * @return list<string> Installed dependency identifiers.
	 * @throws \InvalidArgumentException When the environment, source, or lock is incompatible.
	 * @throws \RuntimeException When an exact package cannot be downloaded or installed.
	 */
	public function install_missing( array $configuration, array $lock, string $build_environment ): array {
		$lock = ( new PortableDependencyLock() )->validate( $lock );
		$this->assert_environment( $lock, $build_environment );
		$theme_request = $configuration['theme'] ?? array();
		if ( isset( $theme_request['repository'] ) ) {
			throw new \InvalidArgumentException( 'Git theme installation is not automated; install the locked commit with the repository-specific workflow.' );
		}
		if ( isset( $theme_request['slug'] ) && ! isset( $lock['theme'] ) ) {
			throw new \InvalidArgumentException( 'The WordPress.org theme is missing from dependencies.lock.json.' );
		}
		if ( isset( $theme_request['slug'], $lock['theme']['slug'] ) && $theme_request['slug'] !== $lock['theme']['slug'] ) {
			throw new \InvalidArgumentException( 'The locked theme does not match the source theme declaration.' );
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
		if ( isset( $theme_request['slug'] ) ) {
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
		}
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! WP_Filesystem() ) {
			throw new \RuntimeException( 'WordPress could not initialize its filesystem for dependency installation.' );
		}
		$downloads = array();
		try {
			foreach ( $packages as $package ) {
				$download = download_url( $package['url'], 60 );
				if ( is_wp_error( $download ) ) {
					throw new \RuntimeException( 'A locked WordPress.org package could not be downloaded: ' . $download->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal download diagnostic is escaped at WP-CLI boundary.
				}
				$downloads[] = array_merge( $package, array( 'file' => $download ) );
			}
			foreach ( $downloads as $download ) {
				$skin = new \Automatic_Upgrader_Skin();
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
	 * Ensures core/toolchain versions match before installing packages.
	 *
	 * @param array<string, mixed> $lock Validated lock.
	 * @param string               $build_environment Current build environment identifier.
	 * @throws \InvalidArgumentException When this runtime is not the locked runtime.
	 */
	private function assert_environment( array $lock, string $build_environment ): void {
		if ( ! hash_equals( $lock['wordpressVersion'], (string) get_bloginfo( 'version' ) ) || ! hash_equals( $lock['phpVersion'], PHP_VERSION ) || ! hash_equals( $lock['staticbergVersion'], $this->staticberg_version() ) || ! hash_equals( $lock['buildEnvironment'], $build_environment ) ) {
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
		$file   = dirname( __DIR__, 2 ) . '/staticberg.php';
		$header = get_file_data( $file, array( 'Version' => 'Version' ), 'plugin' );
		return (string) ( $header['Version'] ?? '' );
	}
}
