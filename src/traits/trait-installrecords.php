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
	abstract public function directory_of( string $key ): string;

	/**
	 * Gets the key WordPress uses for an installed directory.
	 *
	 * @param string $slug Directory name.
	 * @return string Theme directory or plugin file, or an empty string when it is not installed.
	 */
	abstract public function key_of( string $slug ): string;

	/**
	 * Reads a record.
	 *
	 * @param array<string, string> $record Declaration in its source form.
	 * @return ThemeDeclaration|PluginDeclaration Declared theme or plugin.
	 */
	abstract private function declaration( array $record ): ThemeDeclaration|PluginDeclaration;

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
	 * Lists what is installed from GitHub.
	 *
	 * @return array<string, ThemeDeclaration|PluginDeclaration> Declarations by the key WordPress uses.
	 */
	public function from_github(): array {
		$installed = array();
		foreach ( array_keys( (array) get_option( self::OPTION, array() ) ) as $slug ) {
			$key = $this->is_from_github( (string) $slug ) ? $this->key_of( (string) $slug ) : '';
			if ( '' !== $key ) {
				$installed[ $key ] = $this->declaration( $this->record( (string) $slug ) );
			}
		}

		return $installed;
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
	 * @return array<string, string>|null Declaration in its source form, or null when nothing usable is recorded.
	 */
	private function record( string $slug ): ?array {
		$record = ( (array) get_option( self::OPTION, array() ) )[ $slug ] ?? null;
		// Version 0.1.0 kept a theme's declaration under `theme`, beside details that are no longer used.
		$record = $record['theme'] ?? $record;

		// A source that can no longer be declared, such as 0.1.0's "git", counts as nothing recorded.
		$sources = array( ThemeDeclaration::WORDPRESS_ORG, ThemeDeclaration::GITHUB, ThemeDeclaration::LOCAL );

		return in_array( $record['source'] ?? '', $sources, true ) ? $record : null;
	}
}
