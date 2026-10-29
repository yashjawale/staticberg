<?php
/**
 * Synchronizes portable site logo and icon references.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

/**
 * Applies stable media UUIDs to WordPress's site-logo and site-icon options.
 */
final class PortableSiteIdentityAssetsSync {
	private const BASELINE_OPTION = 'staticberg_source_identity_assets_baseline';
	private const FIELDS          = array(
		'logoMediaId' => 'site_logo',
		'iconMediaId' => 'site_icon',
	);

	/**
	 * Preflights portable logo/icon references with a three-way baseline.
	 *
	 * @param array<string, mixed> $configuration Portable site configuration.
	 * @return array{action: string, values: array<string, string>, hash: string}|null Import plan.
	 * @throws \InvalidArgumentException When local identity assets conflict with source.
	 */
	public function prepare_import( array $configuration ): ?array {
		$values = array_intersect_key( $configuration['site'], self::FIELDS );
		if ( array() === $values ) {
			return null;
		}
		$current       = $this->current_values( array_keys( $values ) );
		$incoming_hash = $this->hash( $values );
		$current_hash  = $this->hash( $current );
		$baseline      = get_option( self::BASELINE_OPTION, null );
		if ( ! is_array( $baseline ) ) {
			if ( '' === get_option( 'staticberg_source_identity', '' ) || hash_equals( $incoming_hash, $current_hash ) ) {
				return array(
					'action' => 'apply',
					'values' => $values,
					'hash'   => $incoming_hash,
				);
			}
			throw new \InvalidArgumentException( 'The linked workspace has untracked site identity assets that differ from source.' );
		}
		$baseline_values = array_intersect_key( $baseline, $values );
		if ( array_diff_key( $values, $baseline_values ) && $current !== $values ) {
			throw new \InvalidArgumentException( 'A site identity asset has no baseline and differs locally.' );
		}
		$baseline_values = array_merge( $values, $baseline_values );
		$baseline_hash   = $this->hash( $baseline_values );
		if ( hash_equals( $baseline_hash, $current_hash ) ) {
			$action = hash_equals( $baseline_hash, $incoming_hash ) ? 'unchanged' : 'apply';
		} elseif ( hash_equals( $baseline_hash, $incoming_hash ) ) {
			$action = 'local-only';
		} elseif ( hash_equals( $current_hash, $incoming_hash ) ) {
			$action = 'converged';
		} else {
			throw new \InvalidArgumentException( 'Portable site identity assets have conflicting source and workspace edits.' );
		}
		return array(
			'action' => $action,
			'values' => $values,
			'hash'   => $incoming_hash,
		);
	}

	/**
	 * Captures current logo/icon options and their baseline for transaction rollback.
	 *
	 * @return array<string, mixed> Rollback state.
	 */
	public function capture(): array {
		$options = array();
		$exists  = array();
		foreach ( self::FIELDS as $option ) {
			$options[ $option ] = get_option( $option, 0 );
			$exists[ $option ]  = false !== get_option( $option, false );
		}
		return array(
			'options'         => $options,
			'exists'          => $exists,
			'baseline_exists' => false !== get_option( self::BASELINE_OPTION, false ),
			'baseline'        => get_option( self::BASELINE_OPTION, null ),
		);
	}

	/**
	 * Applies source logo/icon media mappings and stores a new baseline.
	 *
	 * @param array{action: string, values: array<string, string>, hash: string}|null $plan Import plan.
	 * @param array<string, int>                                                      $media_map Portable IDs to attachment IDs.
	 * @throws \InvalidArgumentException When source media has no mapped attachment.
	 * @throws \RuntimeException When WordPress cannot persist identity settings.
	 */
	public function apply_import( ?array $plan, array $media_map ): void {
		if ( null === $plan || in_array( $plan['action'], array( 'unchanged', 'local-only' ), true ) ) {
			return;
		}
		if ( 'apply' === $plan['action'] ) {
			foreach ( $plan['values'] as $field => $portable_id ) {
				$option = self::FIELDS[ $field ];
				if ( ! isset( $media_map[ $portable_id ] ) ) {
					throw new \InvalidArgumentException( sprintf( 'site.%s has no imported WordPress attachment.', $field ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Field is fixed by the schema allowlist.
				}
				update_option( $option, $media_map[ $portable_id ] );
				if ( (int) get_option( $option, 0 ) !== $media_map[ $portable_id ] ) {
					throw new \RuntimeException( 'A portable site identity asset could not be saved.' );
				}
			}
		}
		update_option( self::BASELINE_OPTION, $plan['values'], false );
		if ( get_option( self::BASELINE_OPTION, null ) !== $plan['values'] ) {
			throw new \RuntimeException( 'The portable site identity asset baseline could not be saved.' );
		}
	}

	/**
	 * Restores site identity options and baseline after a failed source import.
	 *
	 * @param array<string, mixed> $backup Captured transaction state.
	 * @return bool Whether all values were restored.
	 */
	public function rollback( array $backup ): bool {
		$success = true;
		foreach ( $backup['options'] as $option => $value ) {
			if ( $backup['exists'][ $option ] ) {
				update_option( $option, $value );
				$restored = get_option( $option, null ) === $value;
			} else {
				delete_option( $option );
				$restored = false === get_option( $option, false );
			}
			if ( ! $restored ) {
				$success = false;
			}
		}
		if ( $backup['baseline_exists'] ) {
			update_option( self::BASELINE_OPTION, $backup['baseline'], false );
		} else {
			delete_option( self::BASELINE_OPTION );
		}
		return $success;
	}

	/**
	 * Merges local logo/icon selections into source with conflict detection.
	 *
	 * @param array<string, mixed> $configuration Source configuration updated in place.
	 * @throws \InvalidArgumentException When source and local selections conflict.
	 */
	public function merge_export( array &$configuration ): void {
		$source_values = array_intersect_key( $configuration['site'], self::FIELDS );
		if ( array() === $source_values ) {
			return;
		}
		$local_values = $this->current_values( array_keys( $source_values ) );
		foreach ( $local_values as $portable_id ) {
			if ( '' !== $portable_id && ! wp_is_uuid( $portable_id, 4 ) ) {
				throw new \InvalidArgumentException( 'A local site identity asset is not mapped to portable media.' );
			}
		}
		$baseline = get_option( self::BASELINE_OPTION, null );
		if ( ! is_array( $baseline ) ) {
			if ( $source_values === $local_values ) {
				return;
			}
			throw new \InvalidArgumentException( 'The linked workspace has no site identity asset baseline.' );
		}
		$baseline_values = array_intersect_key( $baseline, $source_values );
		$baseline_values = array_merge( $source_values, $baseline_values );
		if ( hash_equals( $this->hash( $baseline_values ), $this->hash( $local_values ) ) || $source_values === $local_values ) {
			return;
		}
		if ( ! hash_equals( $this->hash( $baseline_values ), $this->hash( $source_values ) ) ) {
			throw new \InvalidArgumentException( 'Portable site identity assets have conflicting source and workspace edits.' );
		}
		foreach ( $local_values as $field => $portable_id ) {
			if ( '' === $portable_id ) {
				unset( $configuration['site'][ $field ] );
			} else {
				$configuration['site'][ $field ] = $portable_id;
			}
		}
	}

	/**
	 * Reads current WordPress attachment options as portable UUIDs.
	 *
	 * @param string[] $fields Site fields requested.
	 * @return array<string, string> Portable IDs or empty strings.
	 */
	private function current_values( array $fields ): array {
		$values = array();
		foreach ( $fields as $field ) {
			$attachment_id    = (int) get_option( self::FIELDS[ $field ], 0 );
			$portable_id      = 0 < $attachment_id ? get_post_meta( $attachment_id, '_staticberg_source_media_id', true ) : '';
			$values[ $field ] = is_string( $portable_id ) && wp_is_uuid( $portable_id, 4 ) ? $portable_id : ( 0 < $attachment_id ? 'unmapped:' . $attachment_id : '' );
		}
		return $values;
	}

	/**
	 * Hashes a normalized identity-selection map.
	 *
	 * @param array<string, string> $values Portable media references.
	 * @return string SHA-256 digest.
	 */
	private function hash( array $values ): string {
		ksort( $values, SORT_STRING );
		return hash( 'sha256', (string) wp_json_encode( $values ) );
	}
}
