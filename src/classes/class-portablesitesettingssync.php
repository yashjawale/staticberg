<?php
/**
 * Synchronizes the core site identity settings declared by portable source.
 *
 * @package Staticberg
 */

namespace Staticberg;

/**
 * Applies three-way conflict checks to site title, language, and timezone.
 */
final class PortableSiteSettingsSync {
	/**
	 * Site-option key storing the last common source settings baseline.
	 *
	 * @var string
	 */
	private const BASELINE_OPTION = 'staticberg_source_settings_baseline';

	/**
	 * Preflights the core site settings for a source import.
	 *
	 * @param array<string, mixed> $configuration Validated source configuration.
	 * @return array{action: string, values: array<string, string>, hash: string, baseline: mixed} Import plan.
	 * @throws \InvalidArgumentException When local settings diverge from source edits.
	 */
	public function prepare_import( array $configuration ): array {
		$values        = $this->source_values( $configuration );
		$incoming_hash = $this->hash( $values );
		$baseline      = get_option( self::BASELINE_OPTION, null );
		$current       = $this->current_values();
		$current_hash  = $this->hash( $current );
		$identity      = get_option( 'staticberg_source_identity', '' );
		if ( ! is_array( $baseline ) ) {
			if ( '' === $identity ) {
				$action = 'apply';
			} elseif ( hash_equals( $current_hash, $incoming_hash ) ) {
				$action = 'converged';
			} else {
				throw new \InvalidArgumentException( 'This linked workspace has no site-settings baseline and differs from source.' );
			}
		} else {
			$baseline_hash = $this->hash( $baseline );
			if ( hash_equals( $baseline_hash, $current_hash ) ) {
				$action = hash_equals( $baseline_hash, $incoming_hash ) ? 'unchanged' : 'apply';
			} elseif ( hash_equals( $baseline_hash, $incoming_hash ) ) {
				$action = 'local-only';
			} elseif ( hash_equals( $current_hash, $incoming_hash ) ) {
				$action = 'converged';
			} else {
				throw new \InvalidArgumentException( 'Portable site settings have conflicting local and incoming edits.' );
			}
		}

		return array(
			'action'   => $action,
			'values'   => $values,
			'hash'     => $incoming_hash,
			'baseline' => $baseline,
		);
	}

	/**
	 * Captures option values and baseline before applying any source changes.
	 *
	 * @return array{options: array<string, mixed>, baseline_exists: bool, baseline: mixed} Rollback data.
	 */
	public function capture_backup(): array {
		return array(
			'options'         => array(
				'blogname'        => get_option( 'blogname', '' ),
				'WPLANG'          => get_option( 'WPLANG', '' ),
				'timezone_string' => get_option( 'timezone_string', '' ),
			),
			'baseline_exists' => false !== get_option( self::BASELINE_OPTION, false ),
			'baseline'        => get_option( self::BASELINE_OPTION, null ),
		);
	}

	/**
	 * Applies incoming core settings and records their new baseline.
	 *
	 * @param array{action: string, values: array<string, string>, hash: string, baseline: mixed} $plan Preflighted import plan.
	 * @throws \RuntimeException When a WordPress option or baseline write fails.
	 */
	public function apply_import( array $plan ): void {
		if ( 'local-only' === $plan['action'] || 'unchanged' === $plan['action'] ) {
			return;
		}
		if ( 'apply' === $plan['action'] ) {
			foreach ( $this->option_values( $plan['values'] ) as $name => $value ) {
				update_option( $name, $value );
				$actual   = 'WPLANG' === $name ? get_locale() : get_option( $name );
				$expected = 'WPLANG' === $name ? $plan['values']['language'] : $value;
				if ( $actual !== $expected ) {
					throw new \RuntimeException( 'A portable core site setting could not be saved.' );
				}
			}
		}
		update_option( self::BASELINE_OPTION, $plan['values'], false );
		if ( get_option( self::BASELINE_OPTION, null ) !== $plan['values'] ) {
			throw new \RuntimeException( 'The portable site-settings baseline could not be saved.' );
		}
	}

	/**
	 * Restores the site options and baseline after a failed import.
	 *
	 * @param array{options: array<string, mixed>, baseline_exists: bool, baseline: mixed} $backup Captured option values.
	 * @return bool Whether all previous option values were restored.
	 */
	public function rollback( array $backup ): bool {
		$success = true;
		foreach ( $backup['options'] as $name => $value ) {
			update_option( $name, $value );
			if ( get_option( $name ) !== $value ) {
				$success = false;
			}
		}
		if ( $backup['baseline_exists'] ) {
			update_option( self::BASELINE_OPTION, $backup['baseline'], false );
			if ( get_option( self::BASELINE_OPTION, null ) !== $backup['baseline'] ) {
				$success = false;
			}
		} else {
			delete_option( self::BASELINE_OPTION );
			if ( false !== get_option( self::BASELINE_OPTION, false ) ) {
				$success = false;
			}
		}
		return $success;
	}

	/**
	 * Merges workspace core settings into a source configuration using the saved baseline.
	 *
	 * @param array<string, mixed> $configuration Source configuration updated in place.
	 * @throws \InvalidArgumentException When local and source settings diverge.
	 */
	public function merge_export( array &$configuration ): void {
		$source_values = $this->source_values( $configuration );
		$local_values  = $this->current_values();
		$source_hash   = $this->hash( $source_values );
		$local_hash    = $this->hash( $local_values );
		$baseline      = get_option( self::BASELINE_OPTION, null );
		if ( ! is_array( $baseline ) ) {
			if ( hash_equals( $source_hash, $local_hash ) ) {
				return;
			}
			throw new \InvalidArgumentException( 'The linked workspace has no site-settings baseline; refusing an unsafe export.' );
		}

		$baseline_hash = $this->hash( $baseline );
		if ( hash_equals( $baseline_hash, $local_hash ) || hash_equals( $source_hash, $local_hash ) ) {
			return;
		}
		if ( ! hash_equals( $baseline_hash, $source_hash ) ) {
			throw new \InvalidArgumentException( 'Portable site settings have conflicting source and workspace edits.' );
		}
		$configuration['site']['title']    = $local_values['title'];
		$configuration['site']['language'] = str_replace( '_', '-', $local_values['language'] );
		$configuration['site']['timezone'] = $local_values['timezone'];
	}

	/**
	 * Extracts stable source-owned core settings.
	 *
	 * @param array<string, mixed> $configuration Validated source configuration.
	 * @return array<string, string> Canonical portable values.
	 */
	private function source_values( array $configuration ): array {
		$site = $configuration['site'];
		return array(
			'title'    => $site['title'],
			'language' => str_replace( '-', '_', $site['language'] ),
			'timezone' => $site['timezone'],
		);
	}

	/**
	 * Reads current WordPress core site options in canonical portable form.
	 *
	 * @return array<string, string> Current values.
	 */
	private function current_values(): array {
		return array(
			'title'    => (string) get_option( 'blogname', '' ),
			'language' => (string) get_locale(),
			'timezone' => (string) get_option( 'timezone_string', '' ),
		);
	}

	/**
	 * Maps canonical source settings to their WordPress option names.
	 *
	 * @param array<string, string> $values Canonical settings.
	 * @return array<string, string> WordPress options to write.
	 */
	private function option_values( array $values ): array {
		return array(
			'blogname'        => $values['title'],
			'WPLANG'          => get_locale() === $values['language'] ? '' : $values['language'],
			'timezone_string' => $values['timezone'],
		);
	}

	/**
	 * Hashes canonical option values deterministically.
	 *
	 * @param array<string, string> $values Core site settings.
	 * @return string SHA-256 digest.
	 * @throws \RuntimeException When canonical values cannot be encoded.
	 */
	private function hash( array $values ): string {
		ksort( $values, SORT_STRING );
		$encoded = wp_json_encode( $values );
		if ( ! is_string( $encoded ) ) {
			throw new \RuntimeException( 'Portable site settings could not be encoded for conflict detection.' );
		}
		return hash( 'sha256', $encoded );
	}
}
