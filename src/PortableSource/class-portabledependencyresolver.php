<?php
/**
 * Resolves the current WordPress runtime into an exact portable dependency lock.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

use Staticberg\Plugin\Plugin;

/**
 * Captures exact versions from installed active dependencies without downloading or installing code.
 */
final class PortableDependencyResolver {
	/**
	 * Creates a reproducibility lock for the currently active environment.
	 *
	 * @param array<string, mixed> $configuration Portable site configuration.
	 * @param string               $build_environment Exact build environment identifier.
	 * @return array<string, mixed> Validated dependency lock.
	 * @throws \InvalidArgumentException When the declared theme cannot be resolved locally.
	 * @throws \RuntimeException When WordPress dependency metadata is unavailable.
	 */
	public function resolve( array $configuration, string $build_environment ): array {
		// Exact lock identifiers cannot contain version-range operators or whitespace.
		if ( '' === trim( $build_environment ) || preg_match( '/[\s^~*<>|,]/', $build_environment ) ) {
			throw new \InvalidArgumentException( 'The build environment must be an exact non-empty identifier.' );
		}
		$theme_config = $configuration['theme'] ?? array();
		$theme        = wp_get_theme();
		$git_commit   = null;
		if ( isset( $theme_config['repository'] ) ) {
			$git_commit = ( new GitHubThemeDependency() )->resolve_commit( $theme_config['repository'], $theme_config['ref'] );
		} elseif ( isset( $theme_config['slug'] ) && $theme->get_stylesheet() !== $theme_config['slug'] ) {
			throw new \InvalidArgumentException( 'Activate the declared WordPress.org theme before resolving the dependency lock.' );
		}
		if ( ! $theme->exists() || '' === (string) $theme->get( 'Version' ) ) {
			throw new \RuntimeException( 'The active theme does not expose an exact version.' );
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins         = get_plugins();
		$active_plugins  = (array) get_option( 'active_plugins', array() );
		$network_plugins = is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array();
		$active_files    = array_unique( array_merge( $active_plugins, $network_plugins ) );
		$locked_plugins  = array();
		foreach ( $active_files as $plugin_file ) {
			$headers = $plugins[ $plugin_file ] ?? null;
			if ( ! is_array( $headers ) || '' === trim( (string) ( $headers['Version'] ?? '' ) ) ) {
				throw new \RuntimeException( sprintf( 'Active plugin "%s" does not expose an exact version.', $plugin_file ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plugin file is local metadata used for a diagnostic.
			}
			$directory = dirname( $plugin_file );
			$slug      = '.' === $directory ? pathinfo( $plugin_file, PATHINFO_FILENAME ) : basename( $directory );
			// Only WordPress.org-compatible plugin slugs can be written to the dependency lock.
			if ( ! preg_match( '/^[a-z0-9][a-z0-9-]*$/', $slug ) ) {
				throw new \InvalidArgumentException( sprintf( 'Active plugin "%s" has no portable WordPress.org slug.', $plugin_file ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Local plugin file is diagnostic context only.
			}
			$locked_plugins[] = array(
				'slug'    => $slug,
				'version' => (string) $headers['Version'],
			);
		}
		$staticberg_version = $this->staticberg_version();
		$lock               = array(
			'formatVersion'     => 1,
			'wordpressVersion'  => (string) get_bloginfo( 'version' ),
			'phpVersion'        => PHP_VERSION,
			'staticbergVersion' => $staticberg_version,
			'buildEnvironment'  => $build_environment,
			'theme'             => array(
				'slug'    => $theme->get_stylesheet(),
				'version' => (string) $theme->get( 'Version' ),
			),
			'plugins'           => $locked_plugins,
		);
		if ( null !== $git_commit ) {
			$lock['theme']['commit'] = $git_commit;
		}
		return ( new PortableDependencyLock() )->validate( $lock );
	}

	/**
	 * Reads this plugin's version from its checked-in main file header.
	 *
	 * @return string Exact Staticberg version.
	 * @throws \RuntimeException When the plugin header cannot be read.
	 */
	private function staticberg_version(): string {
		$plugin_file = dirname( __DIR__, 2 ) . '/staticberg.php';
		$header      = get_file_data( $plugin_file, array( 'Version' => 'Version' ), 'plugin' );
		if ( ! is_string( $header['Version'] ?? null ) || '' === $header['Version'] ) {
			throw new \RuntimeException( 'Staticberg version metadata is unavailable.' );
		}
		return $header['Version'];
	}
}
