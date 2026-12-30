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
	 * GitHub's color for each kind of alert, the starting point of the default colors.
	 *
	 * @var array<string, string>
	 */
	public const COLORS = array(
		'note'      => '#0969da',
		'tip'       => '#1a7f37',
		'important' => '#8250df',
		'warning'   => '#9a6700',
		'caution'   => '#cf222e',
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
		wp_register_style( self::HANDLE, false, array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- The styles are inline, so there is no file to version.
		wp_add_inline_style( self::HANDLE, self::css() );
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
	 * Gets the styles that tell the kinds apart.
	 *
	 * A theme sets `settings.custom.staticberg.alert` in `theme.json` to change a kind's color or the border's
	 * `width`; WordPress turns those into the properties read here, so style variations can change them too.
	 *
	 * @return string CSS.
	 */
	private static function css(): string {
		$css = '.wp-block-group.markdown-alert{padding-block:.5em;padding-inline:1em;border-inline-start:var(--wp--custom--staticberg--alert--width,4px) solid var(--staticberg-alert)}.markdown-alert-title{color:var(--staticberg-alert)}';
		foreach ( self::COLORS as $type => $color ) {
			// Mixing in the text color keeps the default readable on light and dark themes.
			$default = "color-mix(in srgb,{$color} 70%,currentColor)";
			// No specificity, so any theme rule overrides these colors.
			$css .= ":where(.markdown-alert-{$type}){--staticberg-alert:var(--wp--custom--staticberg--alert--{$type},{$default})}";
		}

		return $css;
	}
}
