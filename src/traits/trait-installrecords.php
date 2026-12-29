<?php
/**
 * Shared bookkeeping of where installed themes and plugins came from.
 *
 * @package Staticberg\Traits
 */

namespace Staticberg\Traits;

use Staticberg\Source\PluginDeclaration;
use Staticberg\Source\ThemeDeclaration;
use Staticberg\Source\PackageFiles;

/**
 * Keeps one declaration per installed directory, in the option the using class names in `OPTION`.
 */
trait InstallRecords {
	/**
	 * Gets the directory name from the key WordPress uses for a theme or plugin.
	 *
	 * @param string $key Theme directory, or plugin file.
	 * @return string Directory name.
	 */
	abstract private function directory_of( string $key ): string;

	/**
	 * Records where an installed directory came from, replacing any earlier record for it.
	 *
	 * @param ThemeDeclaration|PluginDeclaration $declaration Declared theme or plugin.
	 */
	public function save( ThemeDeclaration|PluginDeclaration $declaration ): void {
		$records                       = (array) get_option( self::OPTION, array() );
		$records[ $declaration->slug ] = $declaration->to_array();
		update_option( self::OPTION, $records, false );
	}

	/**
	 * Drops the record of a deleted theme or plugin, so another one in the same directory starts fresh.
	 *
	 * @param string $key     Theme directory, or plugin file, that was deleted.
	 * @param bool   $deleted Whether deleting it worked.
	 */
	public function forget( string $key, bool $deleted ): void {
		$slug    = $this->directory_of( $key );
		$records = (array) get_option( self::OPTION, array() );
		if ( $deleted && isset( $records[ $slug ] ) ) {
			unset( $records[ $slug ] );
			update_option( self::OPTION, $records, false );
		}
	}

	/**
	 * Takes WordPress's own update offers away from what was installed from GitHub.
	 *
	 * WordPress matches by directory name, so it can offer wordpress.org's theme or plugin of the same name.
	 * Applying that, by hand or automatically, would replace the pinned code.
	 *
	 * @param mixed $updates Value of the `update_themes` or `update_plugins` site transient.
	 * @return mixed The same value, without offers for those.
	 */
	public function hide_other_offers( mixed $updates ): mixed {
		if ( ! is_object( $updates ) || empty( $updates->response ) ) {
			return $updates;
		}
		foreach ( array_keys( $updates->response ) as $key ) {
			if ( $this->is_from_github( $this->directory_of( (string) $key ) ) ) {
				unset( $updates->response[ $key ] );
			}
		}

		return $updates;
	}

	/**
	 * Tells whether a directory is recorded as installed from GitHub.
	 *
	 * @param string $slug Directory name.
	 * @return bool True for a GitHub record.
	 */
	public function is_from_github( string $slug ): bool {
		return ThemeDeclaration::GITHUB === ( $this->record( $slug )['source'] ?? '' );
	}

	/**
	 * Gets the hash of the release file a directory was installed from.
	 *
	 * A new release need not change the version header, so a build would otherwise not look out of date.
	 *
	 * @param string $slug Directory name.
	 * @return string SHA-256, or an empty string for any other source.
	 */
	public function package_hash( string $slug ): string {
		return (string) ( $this->record( $slug )['sha256'] ?? '' );
	}

	/**
	 * Tells whether a directory is recorded as coming from the declared release file.
	 *
	 * @param ThemeDeclaration|PluginDeclaration $declaration GitHub declaration.
	 * @return bool True when the recorded ZIP has the declared hash.
	 */
	public function holds( ThemeDeclaration|PluginDeclaration $declaration ): bool {
		return $this->package_hash( $declaration->slug ) === $declaration->sha256;
	}

	/**
	 * Tells whether an installed directory may be replaced with another release.
	 *
	 * @param string $slug      Directory name.
	 * @param string $directory Its path.
	 * @return bool True for a GitHub install without hidden files, `node_modules`, or symlinks, such as a Git checkout.
	 */
	public function can_replace( string $slug, string $directory ): bool {
		return ! is_link( $directory ) && is_dir( $directory ) && $this->is_from_github( $slug ) && PackageFiles::holds_only_included( $directory );
	}

	/**
	 * Looks up the record of one directory.
	 *
	 * @param string $slug Directory name.
	 * @return array<string, string>|null Declaration in its source form, or null when nothing is recorded.
	 */
	private function record( string $slug ): ?array {
		return ( (array) get_option( self::OPTION, array() ) )[ $slug ] ?? null;
	}
}
