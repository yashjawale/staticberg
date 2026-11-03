<?php
/**
 * Synchronizes the core site identity settings declared by portable source.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

/**
 * Applies three-way conflict checks to the supported portable site settings.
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
	 * @return array{action: string, values: array<string, mixed>, hash: string, baseline: mixed} Import plan.
	 * @throws \InvalidArgumentException When local settings diverge from source edits.
	 */
	public function prepare_import( array $configuration ): array {
		$values        = $this->source_values( $configuration );
		$incoming_hash = $this->hash( $values );
		$baseline      = get_option( self::BASELINE_OPTION, null );
		$current       = $this->current_values( array_keys( $values ) );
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
			$baseline_values = array_intersect_key( $baseline, $values );
			foreach ( array_diff_key( $values, $baseline_values ) as $field => $incoming ) {
				if ( $current[ $field ] !== $incoming ) {
					throw new \InvalidArgumentException( sprintf( 'Portable site setting "%s" has no baseline and differs locally.', $field ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Setting name is fixed by the schema allowlist.
				}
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
				'blogname'            => get_option( 'blogname', '' ),
				'WPLANG'              => get_option( 'WPLANG', '' ),
				'timezone_string'     => get_option( 'timezone_string', '' ),
				'blogdescription'     => get_option( 'blogdescription', '' ),
				'permalink_structure' => get_option( 'permalink_structure', '' ),
				'show_on_front'       => get_option( 'show_on_front', 'posts' ),
				'page_on_front'       => get_option( 'page_on_front', 0 ),
				'page_for_posts'      => get_option( 'page_for_posts', 0 ),
				'posts_per_page'      => get_option( 'posts_per_page', 10 ),
			),
			'locale'          => get_locale(),
			'baseline_exists' => false !== get_option( self::BASELINE_OPTION, false ),
			'baseline'        => get_option( self::BASELINE_OPTION, null ),
		);
	}

	/**
	 * Applies incoming core settings and records their new baseline.
	 *
	 * @param array{action: string, values: array<string, mixed>, hash: string, baseline: mixed} $plan Preflighted import plan.
	 * @throws \RuntimeException When a WordPress option or baseline write fails.
	 */
	public function apply_import( array $plan ): void {
		if ( 'local-only' === $plan['action'] || 'unchanged' === $plan['action'] ) {
			return;
		}
		if ( 'apply' === $plan['action'] ) {
			foreach ( $this->option_values( $plan['values'] ) as $name => $value ) {
				if ( 'permalink_structure' === $name && isset( $GLOBALS['wp_rewrite'] ) && $GLOBALS['wp_rewrite'] instanceof \WP_Rewrite ) {
					// Keep the current request's rewrite object in sync as well as the option used on later requests.
					$GLOBALS['wp_rewrite']->set_permalink_structure( (string) $value );
				} else {
					update_option( $name, $value );
				}
			}
			if ( array_key_exists( 'language', $plan['values'] ) ) {
				// Core caches the default text domain; reload it so the current request follows the imported locale.
				$GLOBALS['locale'] = $plan['values']['language']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Update WordPress's cached locale after the source explicitly changes WPLANG.
				unload_textdomain( 'default' );
				load_default_textdomain( $plan['values']['language'] );
			}
			if ( $this->current_values( array_keys( $plan['values'] ) ) !== $plan['values'] ) {
				throw new \RuntimeException( 'A portable site setting could not be saved.' );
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
			if ( 'permalink_structure' === $name && isset( $GLOBALS['wp_rewrite'] ) && $GLOBALS['wp_rewrite'] instanceof \WP_Rewrite ) {
				$GLOBALS['wp_rewrite']->set_permalink_structure( (string) $value );
			} else {
				update_option( $name, $value );
			}
			$actual = get_option( $name );
			if ( $actual !== $value ) {
				$success = false;
			}
		}
		if ( isset( $backup['options']['WPLANG'] ) ) {
			$GLOBALS['locale'] = $backup['locale']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore WordPress's cached locale as part of import rollback.
			unload_textdomain( 'default' );
			load_default_textdomain( $backup['locale'] );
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
		$local_values  = $this->current_values( array_keys( $source_values ) );
		$source_hash   = $this->hash( $source_values );
		$local_hash    = $this->hash( $local_values );
		$baseline      = get_option( self::BASELINE_OPTION, null );
		if ( ! is_array( $baseline ) ) {
			if ( hash_equals( $source_hash, $local_hash ) ) {
				return;
			}
			throw new \InvalidArgumentException( 'The linked workspace has no site-settings baseline; refusing an unsafe export.' );
		}

		$baseline_values = array_intersect_key( $baseline, $source_values );
		foreach ( array_diff_key( $source_values, $baseline_values ) as $field => $incoming ) {
			if ( $local_values[ $field ] !== $incoming ) {
				throw new \InvalidArgumentException( sprintf( 'Portable site setting "%s" has no baseline; refusing an unsafe export.', $field ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Setting name is fixed by the schema allowlist.
			}
		}
		$baseline_values = array_merge( $source_values, $baseline_values );
		$baseline_hash   = $this->hash( $baseline_values );
		if ( hash_equals( $baseline_hash, $local_hash ) || hash_equals( $source_hash, $local_hash ) ) {
			return;
		}
		if ( ! hash_equals( $baseline_hash, $source_hash ) ) {
			throw new \InvalidArgumentException( 'Portable site settings have conflicting source and workspace edits.' );
		}
		$configuration['site']['title']    = $local_values['title'];
		$configuration['site']['language'] = str_replace( '_', '-', $local_values['language'] );
		$configuration['site']['timezone'] = $local_values['timezone'];
		if ( array_key_exists( 'tagline', $source_values ) ) {
			$configuration['site']['tagline'] = $local_values['tagline'];
		}
		foreach ( array( 'permalinkStructure', 'showOnFront', 'frontPageId', 'postsPageId', 'postsPerPage' ) as $field ) {
			if ( array_key_exists( $field, $source_values ) ) {
				$configuration['site']['settings'][ $field ] = $local_values[ $field ];
			}
		}
	}

	/**
	 * Extracts stable source-owned core settings.
	 *
	 * @param array<string, mixed> $configuration Validated source configuration.
	 * @return array<string, mixed> Canonical portable values.
	 */
	private function source_values( array $configuration ): array {
		$site   = $configuration['site'];
		$values = array(
			'title'    => $site['title'],
			'language' => str_replace( '-', '_', $site['language'] ),
			'timezone' => $site['timezone'],
		);
		if ( array_key_exists( 'tagline', $site ) ) {
			$values['tagline'] = $site['tagline'];
		}
		foreach ( $site['settings'] ?? array() as $field => $value ) {
			$values[ $field ] = $value;
		}
		return $values;
	}

	/**
	 * Reads current WordPress core site options in canonical portable form.
	 *
	 * @param string[] $fields Portable fields to read.
	 * @return array<string, mixed> Current values normalized to stable source identities.
	 */
	private function current_values( array $fields ): array {
		$values = array();
		foreach ( $fields as $field ) {
			switch ( $field ) {
				case 'title':
					$values[ $field ] = (string) get_option( 'blogname', '' );
					break;
				case 'language':
					$language         = (string) get_option( 'WPLANG', '' );
					$values[ $field ] = '' !== $language ? $language : $this->default_language();
					break;
				case 'timezone':
					$values[ $field ] = (string) get_option( 'timezone_string', '' );
					break;
				case 'tagline':
					$values[ $field ] = (string) get_option( 'blogdescription', '' );
					break;
				case 'permalinkStructure':
					$values[ $field ] = (string) get_option( 'permalink_structure', '' );
					break;
				case 'showOnFront':
					$values[ $field ] = (string) get_option( 'show_on_front', 'posts' );
					break;
				case 'frontPageId':
					$values[ $field ] = $this->portable_page_id( (int) get_option( 'page_on_front', 0 ) );
					break;
				case 'postsPageId':
					$values[ $field ] = $this->portable_page_id( (int) get_option( 'page_for_posts', 0 ) );
					break;
				case 'postsPerPage':
					$values[ $field ] = (int) get_option( 'posts_per_page', 10 );
					break;
			}
		}
		return $values;
	}

	/** Returns WordPress's configured default locale without trusting the request-cached get_locale() value. */
	private function default_language(): string {
		if ( defined( 'WPLANG' ) && is_string( WPLANG ) && '' !== WPLANG ) {
			return WPLANG;
		}
		if ( isset( $GLOBALS['wp_local_package'] ) && is_string( $GLOBALS['wp_local_package'] ) && '' !== $GLOBALS['wp_local_package'] ) {
			return $GLOBALS['wp_local_package'];
		}
		return is_multisite() ? (string) get_site_option( 'WPLANG', 'en_US' ) : 'en_US';
	}

	/**
	 * Maps canonical source settings to their WordPress option names.
	 *
	 * @param array<string, mixed> $values Canonical settings.
	 * @return array<string, mixed> WordPress options to write.
	 * @throws \InvalidArgumentException When a portable page setting cannot be mapped.
	 */
	private function option_values( array $values ): array {
		$options    = array(
			'blogname'        => $values['title'],
			'WPLANG'          => $values['language'],
			'timezone_string' => $values['timezone'],
		);
		$option_map = array(
			'tagline'            => 'blogdescription',
			'permalinkStructure' => 'permalink_structure',
			'showOnFront'        => 'show_on_front',
			'postsPerPage'       => 'posts_per_page',
		);
		foreach ( $option_map as $field => $option ) {
			if ( array_key_exists( $field, $values ) ) {
				$options[ $option ] = $values[ $field ];
			}
		}
		foreach ( array(
			'frontPageId' => 'page_on_front',
			'postsPageId' => 'page_for_posts',
		) as $field => $option ) {
			if ( array_key_exists( $field, $values ) ) {
				$post_id = ( new PortableIdMapper() )->find_post_id( $values[ $field ] );
				$post    = get_post( $post_id );
				if ( 0 === $post_id || ! $post instanceof \WP_Post || 'page' !== $post->post_type ) {
					throw new \InvalidArgumentException( sprintf( 'Portable site setting "%s" does not resolve to an imported page.', $field ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Field name is fixed by the schema allowlist.
				}
				$options[ $option ] = $post_id;
			}
		}
		return $options;
	}

	/**
	 * Resolves a WordPress page option to a portable UUID for conflict comparisons.
	 *
	 * @param int $post_id Selected WordPress page ID, or zero for no selection.
	 * @return string Empty, a stable portable UUID, or an unmapped conflict sentinel.
	 */
	private function portable_page_id( int $post_id ): string {
		if ( 0 === $post_id ) {
			return '';
		}
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || 'page' !== $post->post_type ) {
			return 'unmapped:' . $post_id;
		}
		$portable_id = get_post_meta( $post_id, '_staticberg_source_id', true );
		return is_string( $portable_id ) && '' !== $portable_id ? $portable_id : 'unmapped:' . $post_id;
	}

	/**
	 * Hashes canonical option values deterministically.
	 *
	 * @param array<string, mixed> $values Core site settings.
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
