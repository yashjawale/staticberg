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
	 * The shapes of each kind's icon, drawn with a line on a 24 by 24 grid.
	 *
	 * The kinds differ in shape as well as color, so they can be told apart without seeing color.
	 *
	 * @var array<string, string>
	 */
	private const ICONS = array(
		'note'      => '<circle cx="12" cy="12" r="9"/><path d="M12 11v6M12 7.5v.01"/>',
		'tip'       => '<path d="M9 18h6M10 21h4M9 15c0-2-3-3-3-6a6 6 0 0 1 12 0c0 3-3 4-3 6z"/>',
		'important' => '<path d="M4 4h16v12h-9l-5 4v-4H4zM12 7v3.5M12 13v.01"/>',
		'warning'   => '<path d="M12 3 2.5 20h19zM12 10v4M12 17v.01"/>',
		'caution'   => '<path d="M8 3h8l5 5v8l-5 5H8l-5-5V8zM12 7.5v6M12 16.5v.01"/>',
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
	 * The icon is a mask before the title, so it takes the title's color and adds nothing to the content.
	 *
	 * A theme sets `settings.custom.staticberg.alert` in `theme.json` to change a kind's color or the border's
	 * `width`; WordPress turns those into the properties read here, so style variations can change them too.
	 *
	 * @return string CSS.
	 */
	private static function css(): string {
		$css = '.wp-block-group.markdown-alert{padding-block:.5em;padding-inline:1em;border-inline-start:var(--wp--custom--staticberg--alert--width,4px) solid var(--staticberg-alert)}.markdown-alert-title{color:var(--staticberg-alert)}'
			// A title belongs to the text under it, so they sit closer than two blocks do.
			. '.markdown-alert>.markdown-alert-title{margin-block-end:0}.markdown-alert>.markdown-alert-title+*{margin-block-start:.5em}'
			// Lighter than bold, to sit evenly beside the icon's lines.
			. ':where(.markdown-alert-title) strong{font-weight:600}'
			// Only the pseudo-element counts toward specificity, so a theme's `.markdown-alert-title::before` wins.
			. ':where(.markdown-alert .markdown-alert-title)::before{content:"";display:inline-block;inline-size:1.15em;block-size:1.15em;margin-inline-end:.4em;vertical-align:-.22em;background-color:currentColor;mask:var(--staticberg-alert-icon) center/contain no-repeat}'
			// Forced colors would otherwise paint the shape in the page's background.
			. '@media (forced-colors:active){:where(.markdown-alert .markdown-alert-title)::before{background-color:CanvasText}}';
		foreach ( self::COLORS as $type => $color ) {
			// Mixing in the text color keeps the default readable on light and dark themes.
			$default = "color-mix(in srgb,{$color} 70%,currentColor)";
			$icon    = rawurlencode( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="black" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round">' . self::ICONS[ $type ] . '</svg>' );
			// No specificity, so any theme rule overrides these colors and icons.
			$css .= ":where(.markdown-alert-{$type}){--staticberg-alert:var(--wp--custom--staticberg--alert--{$type},{$default});--staticberg-alert-icon:url(\"data:image/svg+xml,{$icon}\")}";
		}

		return $css;
	}
}
