<?php
/**
 * Reads and applies the allowlisted WordPress site settings.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Maps WordPress options to the normalized settings of {@see SiteSettingsDocument}. Only these options are handled; there is no general options dump.
 */
final class SiteSettings {
	/**
	 * Settings that name a media file, mapped to the option holding its attachment ID.
	 *
	 * @var array<string, string>
	 */
	public const MEDIA_OPTIONS = array(
		'logo' => 'site_logo',
		'icon' => 'site_icon',
	);

	/**
	 * Reads the current settings.
	 *
	 * @param array<int, string> $page_paths Source path of each exported page, by page ID.
	 * @param ExportedMedia      $media      Collector that receives the logo and site icon, which source carries as media files.
	 * @return array<string, mixed> Normalized settings with keys in output order.
	 * @throws SourceException With code `missing_reference` when the front page, posts page, logo, or site icon cannot be exported.
	 */
	public function read( array $page_paths, ExportedMedia $media ): array {
		$permalinks = array( 'structure' => (string) get_option( 'permalink_structure' ) );
		foreach ( array(
			'categoryBase' => 'category_base',
			'tagBase'      => 'tag_base',
		) as $key => $option ) {
			if ( '' !== (string) get_option( $option ) ) {
				$permalinks[ $key ] = (string) get_option( $option );
			}
		}

		$homepage = array( 'show' => 'page' === get_option( 'show_on_front' ) ? 'page' : 'posts' );
		if ( 'page' === $homepage['show'] ) {
			foreach ( array(
				'page'      => 'page_on_front',
				'postsPage' => 'page_for_posts',
			) as $key => $option ) {
				$page_id = (int) get_option( $option );
				if ( $page_id > 0 && ! isset( $page_paths[ $page_id ] ) ) {
					throw SourceException::create(
						'missing_reference',
						sprintf(
							/* translators: %s: page title. */
							__( 'The homepage setting uses the page "%s", which is not a published page without a password.', 'staticberg' ),
							get_the_title( $page_id )
						),
						SiteSettingsDocument::PATH
					);
				}
				if ( $page_id > 0 ) {
					$homepage[ $key ] = $page_paths[ $page_id ];
				}
			}
		}

		$settings = array(
			// WordPress HTML-escapes these two options when saving, so decoding them is the exact inverse and keeps source readable.
			'title'        => wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ),
			'tagline'      => wp_specialchars_decode( (string) get_option( 'blogdescription' ), ENT_QUOTES ),
			'language'     => str_replace( '_', '-', '' === (string) get_option( 'WPLANG' ) ? 'en_US' : (string) get_option( 'WPLANG' ) ),
			'timezone'     => wp_timezone_string(),
			'postsPerPage' => (int) get_option( 'posts_per_page' ),
			'permalinks'   => $permalinks,
			'homepage'     => $homepage,
		);
		foreach ( self::MEDIA_OPTIONS as $key => $option ) {
			$attachment_id = (int) get_option( $option );
			if ( $attachment_id > 0 ) {
				$settings[ $key ] = $media->register_id( $attachment_id, SiteSettingsDocument::PATH );
			}
		}

		return $settings;
	}

	/**
	 * Applies the logo and site icon once their files are in the media library.
	 *
	 * @param array<string, mixed> $settings  Normalized settings.
	 * @param array<string, int>   $media_ids Attachment IDs by portable media path.
	 */
	public function apply_media( array $settings, array $media_ids ): void {
		foreach ( self::MEDIA_OPTIONS as $key => $option ) {
			if ( isset( $settings[ $key ] ) ) {
				update_option( $option, $media_ids[ $settings[ $key ] ] );
			}
		}
	}

	/**
	 * Applies the settings that content import depends on: everything except page references.
	 *
	 * Call this before importing content so the timezone is in place for local publish dates.
	 *
	 * @param array<string, mixed> $settings Normalized settings.
	 */
	public function apply_general( array $settings ): void {
		global $wp_rewrite;

		foreach ( array(
			'title'        => 'blogname',
			'tagline'      => 'blogdescription',
			'postsPerPage' => 'posts_per_page',
		) as $key => $option ) {
			if ( isset( $settings[ $key ] ) ) {
				update_option( $option, $settings[ $key ] );
			}
		}
		if ( isset( $settings['language'] ) ) {
			$locale = str_replace( '-', '_', $settings['language'] );
			// WordPress stores an empty value for its built-in English locale.
			update_option( 'WPLANG', 'en_US' === $locale ? '' : $locale );
		}
		if ( isset( $settings['timezone'] ) ) {
			$this->apply_timezone( $settings['timezone'] );
		}

		$permalinks = $settings['permalinks'] ?? array();
		if ( isset( $permalinks['structure'] ) ) {
			$wp_rewrite->set_permalink_structure( $permalinks['structure'] );
		}
		if ( isset( $permalinks['categoryBase'] ) ) {
			$wp_rewrite->set_category_base( $permalinks['categoryBase'] );
		}
		if ( isset( $permalinks['tagBase'] ) ) {
			$wp_rewrite->set_tag_base( $permalinks['tagBase'] );
		}
	}

	/**
	 * Applies the front page and posts page once the pages exist.
	 *
	 * @param array<string, mixed> $settings Normalized settings.
	 * @param array<string, int>   $page_ids Imported page IDs by page path.
	 */
	public function apply_homepage( array $settings, array $page_ids ): void {
		$homepage = $settings['homepage'] ?? null;
		if ( null === $homepage ) {
			return;
		}

		update_option( 'show_on_front', $homepage['show'] );
		update_option( 'page_on_front', $page_ids[ $homepage['page'] ?? '' ] ?? 0 );
		update_option( 'page_for_posts', $page_ids[ $homepage['postsPage'] ?? '' ] ?? 0 );
	}

	/**
	 * Stores a named zone or a fixed offset the way WordPress's settings screen does.
	 *
	 * @param string $timezone Named zone such as `Europe/Paris`, or an offset such as `+05:30`.
	 */
	private function apply_timezone( string $timezone ): void {
		if ( preg_match( '/^([+-])(\d{2}):(\d{2})$/', $timezone, $parts ) ) {
			update_option( 'timezone_string', '' );
			update_option( 'gmt_offset', (float) ( $parts[1] . ( (int) $parts[2] + (int) $parts[3] / 60 ) ) );
			return;
		}

		update_option( 'timezone_string', $timezone );
		update_option( 'gmt_offset', 0 );
	}
}
