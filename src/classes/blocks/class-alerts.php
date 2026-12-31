<?php
/**
 * Styles of alerts, which are group blocks with a class for their kind.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Traits\Singleton;

/**
 * Colors the alerts of Markdown pages and the ones inserted in the editor.
 *
 * Both are ordinary group blocks, so their content stays without the plugin.
 */
final class Alerts {
	use Singleton;

	/**
	 * The kinds of alert, and WordPress's icon for each.
	 *
	 * The kinds differ in shape as well as color, so they can be told apart without seeing color. `caution` takes
	 * the shield because WordPress's `core/caution` is a circle much like `core/info`.
	 *
	 * @var array<string, string>
	 */
	public const ICONS = array(
		'note'      => 'core/info',
		'tip'       => 'core/tip',
		'important' => 'core/comment',
		'warning'   => 'core/error',
		'caution'   => 'core/shield',
	);

	/**
	 * Handle of the styles.
	 *
	 * @var string
	 */
	private const HANDLE = 'staticberg-alerts';

	/**
	 * Registers the hooks.
	 */
	public function init(): void {
		add_action( 'init', array( $this, 'register_styles' ) );
		add_filter( 'render_block_core/group', array( $this, 'enqueue_for_alert' ), 10, 2 );
		add_action( 'enqueue_block_assets', array( $this, 'enqueue_in_editor' ) );
	}

	/**
	 * Registers the styles.
	 */
	public function register_styles(): void {
		$file = dirname( __DIR__, 2 ) . '/frontend/alerts.css';
		wp_register_style(
			self::HANDLE,
			plugins_url( 'src/frontend/alerts.css', dirname( __DIR__, 3 ) . '/staticberg.php' ),
			array(),
			// From the contents, so two builds of one plugin write the same address.
			(string) hash_file( 'crc32b', $file )
		);
		// Lets WordPress print so small a file inside the page instead of linking to it.
		wp_style_add_data( self::HANDLE, 'path', $file );
		wp_add_inline_style( self::HANDLE, self::icon_css() );
	}

	/**
	 * Loads the styles where an alert is shown, rather than wherever a group is.
	 *
	 * @param string               $content Rendered block.
	 * @param array<string, mixed> $block   Parsed block.
	 * @return string The block, unchanged.
	 */
	public function enqueue_for_alert( string $content, array $block ): string {
		if ( in_array( 'markdown-alert', explode( ' ', (string) ( $block['attrs']['className'] ?? '' ) ), true ) ) {
			wp_enqueue_style( self::HANDLE );
		}

		return $content;
	}

	/**
	 * Loads the styles in the editor, where blocks are not rendered by PHP.
	 */
	public function enqueue_in_editor(): void {
		// The hook also runs on the public site, where alerts load the styles themselves.
		if ( is_admin() ) {
			wp_enqueue_style( self::HANDLE );
		}
	}

	/**
	 * Gets an icon ready to be a mask: a line as heavy as the title's letters, in an SVG that stands on its own.
	 *
	 * WordPress 7.1 draws these icons as filled shapes, which an outline thickens. 7.2 draws them as outlines, so
	 * theirs is widened: a second `stroke` attribute would make the SVG invalid and show nothing.
	 *
	 * @param string $svg Icon from WordPress.
	 * @return string The SVG.
	 */
	public static function mask_icon( string $svg ): string {
		return (string) preg_replace_callback(
			'/<svg\b[^>]*>/',
			static function ( array $root ): string {
				$width = preg_match( '/\sstroke-width="([\d.]+)"/', $root[0], $drawn ) ? (float) $drawn[1] + 0.55 : 0.55;
				$tag   = (string) preg_replace( '/\sstroke(?:-width|-linejoin)?="[^"]*"/', '', $root[0] );

				// WordPress's sanitizer can lowercase `viewBox`, which an SVG outside of HTML does not recognize.
				return str_replace(
					array( '<svg', ' viewbox=' ),
					array( '<svg stroke="black" stroke-width="' . $width . '" stroke-linejoin="round"', ' viewBox=' ),
					$tag
				);
			},
			$svg,
			1
		);
	}

	/**
	 * Gets the one part of the styles that is not in `alerts.css`: the icons, which WordPress supplies.
	 *
	 * @return string CSS.
	 */
	private static function icon_css(): string {
		$css = '';
		foreach ( self::ICONS as $type => $name ) {
			$icon = rawurlencode( self::mask_icon( wp_get_icon( $name ) ) );
			// No specificity, so any theme rule overrides these icons.
			$css .= ":where(.markdown-alert-{$type}){--staticberg-alert-icon:url(\"data:image/svg+xml,{$icon}\")}";
		}

		return $css;
	}
}
