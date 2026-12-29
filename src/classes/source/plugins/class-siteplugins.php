<?php
/**
 * Relates the running site's plugins to source declarations.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Says which pinned source each active plugin has, and requires the declared ones before an import.
 *
 * A record is written only by {@see PluginInstaller}, for what it put on the site. A plugin
 * without one was added some other way, and is pinned to WordPress.org when WordPress knows it from there.
 */
final class SitePlugins {
	/** Option mapping plugin directory names to the declaration in its source form. */
	public const OPTION = 'staticberg_plugins';

	/**
	 * Describes every active plugin other than Staticberg as export would record it.
	 *
	 * @return list<array{name: string, slug: string, declaration: PluginDeclaration|null, warning: string}> One entry per plugin, in slug order. A null declaration means export leaves it out, and `warning` says why or what was assumed.
	 */
	public function describe(): array {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		$own     = plugin_basename( dirname( __DIR__, 4 ) . '/staticberg.php' );
		$plugins = get_plugins();
		$entries = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			// A file can stay listed after its plugin was removed; WordPress drops it on the next admin visit.
			if ( $file === $own || ! isset( $plugins[ $file ] ) ) {
				continue;
			}
			$slug                           = dirname( $file );
			$name                           = (string) $plugins[ $file ]['Name'];
			$entries[ $slug . '/' . $file ] = array(
				'name' => $name,
				'slug' => '.' === $slug ? basename( $file, '.php' ) : $slug,
			) + $this->pin( $file, $name, (string) $plugins[ $file ]['Version'] );
		}
		ksort( $entries, SORT_STRING );

		return array_values( $entries );
	}

	/**
	 * Requires every declared plugin to be installed and active before content is imported.
	 *
	 * @param PluginDeclaration[] $plugins Declared plugins.
	 * @throws SourceException With code `plugin_mismatch`.
	 */
	public function assert_active( array $plugins ): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		foreach ( $plugins as $declaration ) {
			$file    = $this->main_file( $declaration->slug );
			$matches = '' !== $file && is_plugin_active( $file );
			if ( $matches && PluginDeclaration::WORDPRESS_ORG === $declaration->source ) {
				$matches = $this->version( $file ) === $declaration->version;
			}
			// Installed files do not show their release, so only what Staticberg installed counts.
			if ( $matches && PluginDeclaration::GITHUB === $declaration->source ) {
				$matches = $this->holds( $declaration );
			}
			if ( ! $matches ) {
				throw SourceException::create(
					'plugin_mismatch',
					sprintf(
						/* translators: %s: plugin slug. */
						__( 'The declared plugin "%s" must be installed and active before import. Run "wp staticberg install-plugin" with the same --source first.', 'staticberg' ),
						$declaration->slug
					),
					SiteSettingsDocument::PATH
				);
			}
		}
	}

	/**
	 * Tells whether Staticberg recorded an installed plugin as coming from the declared release file.
	 *
	 * @param PluginDeclaration $declaration GitHub declaration.
	 * @return bool True when the recorded ZIP has the declared hash.
	 */
	public function holds( PluginDeclaration $declaration ): bool {
		return $this->package_hash( $declaration->slug ) === $declaration->sha256;
	}

	/**
	 * Tells whether a plugin directory is recorded as installed from GitHub.
	 *
	 * @param string $slug Plugin directory name.
	 * @return bool True for a GitHub record.
	 */
	public function is_from_github( string $slug ): bool {
		return PluginDeclaration::GITHUB === ( $this->record( $slug )['source'] ?? '' );
	}

	/**
	 * Gets the hash of the release file a plugin directory was installed from.
	 *
	 * A new release need not change the version header, so a build would otherwise not look out of date.
	 *
	 * @param string $slug Plugin directory name.
	 * @return string SHA-256, or an empty string for any other plugin.
	 */
	public function package_hash( string $slug ): string {
		return (string) ( $this->record( $slug )['sha256'] ?? '' );
	}

	/**
	 * Records where an installed plugin came from.
	 *
	 * @param PluginDeclaration $declaration Declared plugin.
	 */
	public function save( PluginDeclaration $declaration ): void {
		$records                       = (array) get_option( self::OPTION, array() );
		$records[ $declaration->slug ] = $declaration->to_array();
		update_option( self::OPTION, $records, false );
	}

	/**
	 * Drops the record of a deleted plugin, so another one in the same directory starts fresh.
	 *
	 * @param string $file    Plugin file that was deleted.
	 * @param bool   $deleted Whether deleting it worked.
	 */
	public function forget( string $file, bool $deleted ): void {
		$records = (array) get_option( self::OPTION, array() );
		if ( $deleted && isset( $records[ dirname( $file ) ] ) ) {
			unset( $records[ dirname( $file ) ] );
			update_option( self::OPTION, $records, false );
		}
	}

	/**
	 * Takes WordPress's own update offers away from plugins installed from GitHub.
	 *
	 * WordPress matches plugins by directory name, so it can offer wordpress.org's plugin of the same name.
	 * Applying that would replace the pinned code.
	 *
	 * @param mixed $updates Value of the `update_plugins` site transient.
	 * @return mixed The same value, without offers for those plugins.
	 */
	public function hide_other_offers( mixed $updates ): mixed {
		if ( ! is_object( $updates ) || empty( $updates->response ) ) {
			return $updates;
		}
		foreach ( array_keys( $updates->response ) as $file ) {
			if ( $this->is_from_github( dirname( (string) $file ) ) ) {
				unset( $updates->response[ $file ] );
			}
		}

		return $updates;
	}

	/**
	 * Finds the file WordPress activates a plugin directory by.
	 *
	 * @param string $slug Plugin directory name.
	 * @return string Path below the plugins directory, or an empty string when the directory holds no plugin.
	 */
	public function main_file( string $slug ): string {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		if ( ! is_dir( WP_PLUGIN_DIR . '/' . $slug ) ) {
			return '';
		}
		// get_plugins() also lists files one level down, such as a bundled library's.
		$files = array_filter( array_keys( get_plugins( '/' . $slug ) ), static fn( string $file ): bool => ! str_contains( $file, '/' ) );
		if ( array() === $files ) {
			return '';
		}

		return $slug . '/' . ( in_array( $slug . '.php', $files, true ) ? $slug . '.php' : reset( $files ) );
	}

	/**
	 * Reads an installed plugin's version header.
	 *
	 * @param string $file Path below the plugins directory.
	 * @return string Version.
	 */
	public function version( string $file ): string {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		return (string) get_plugin_data( WP_PLUGIN_DIR . '/' . $file, false, false )['Version'];
	}

	/**
	 * Chooses what export writes for one active plugin.
	 *
	 * @param string $file    Path below the plugins directory.
	 * @param string $name    Plugin name.
	 * @param string $version Installed version.
	 * @return array{declaration: PluginDeclaration|null, warning: string} The pin, if there is one, and why not or what was assumed.
	 */
	private function pin( string $file, string $name, string $version ): array {
		$slug = dirname( $file );
		if ( '.' === $slug ) {
			/* translators: %s: plugin name. */
			return $this->left_out( __( 'The plugin "%s" is a single file without a folder, which source cannot declare. It is left out.', 'staticberg' ), $name );
		}

		$record = $this->record( $slug );
		if ( $this->is_from_github( $slug ) ) {
			return array(
				'declaration' => PluginDeclaration::from_array( $record, '' ),
				'warning'     => '',
			);
		}

		$listed = null === $record ? $this->is_listed( $file ) : true;
		if ( false === $listed ) {
			/* translators: %s: plugin name. */
			return $this->left_out( __( 'The plugin "%s" is not in the WordPress.org directory, so it cannot be pinned. It is left out; install it from a GitHub release with Staticberg to include it.', 'staticberg' ), $name );
		}
		if ( ! PluginDeclaration::is_version( $version ) || 'staticberg' === strtolower( $slug ) ) {
			/* translators: %s: plugin name. */
			return $this->left_out( __( 'The plugin "%s" has no exact version to pin. It is left out.', 'staticberg' ), $name );
		}

		return array(
			'declaration' => PluginDeclaration::from_array(
				array(
					'source'  => PluginDeclaration::WORDPRESS_ORG,
					'slug'    => $slug,
					'version' => $version,
				),
				''
			),
			'warning'     => true === $listed ? '' : sprintf(
				/* translators: 1: plugin name, 2: version. */
				__( 'WordPress has not checked where the plugin "%1$s" comes from, so version %2$s was recorded as a WordPress.org plugin. If it did not come from there, a rebuild will fail or use different code.', 'staticberg' ),
				$name,
				$version
			),
		);
	}

	/**
	 * Words an entry export leaves out.
	 *
	 * @param string $message Translated message with a placeholder for the name.
	 * @param string $name    Plugin name.
	 * @return array{declaration: null, warning: string} Entry.
	 */
	private function left_out( string $message, string $name ): array {
		return array(
			'declaration' => null,
			'warning'     => sprintf( $message, $name ),
		);
	}

	/**
	 * Asks WordPress's last update check, which covers every installed plugin, whether the directory has this one.
	 *
	 * @param string $file Path below the plugins directory.
	 * @return bool|null Null when no check has seen the plugin.
	 */
	private function is_listed( string $file ): ?bool {
		$updates = get_site_transient( 'update_plugins' );
		$entry   = $updates->response[ $file ] ?? $updates->no_update[ $file ] ?? null;
		if ( str_starts_with( (string) ( $entry->id ?? '' ), 'w.org/plugins/' ) ) {
			return true;
		}

		return isset( $updates->checked[ $file ] ) ? false : null;
	}

	/**
	 * Looks up the record of one plugin directory.
	 *
	 * @param string $slug Plugin directory name.
	 * @return array<string, string>|null Declaration in its source form, or null when nothing is recorded.
	 */
	private function record( string $slug ): ?array {
		return ( (array) get_option( self::OPTION, array() ) )[ $slug ] ?? null;
	}
}
