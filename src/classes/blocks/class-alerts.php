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
	 * WordPress's icon for each kind of alert.
	 *
	 * The kinds differ in shape as well as color, so they can be told apart without seeing color. `caution` takes
	 * the shield because WordPress's `core/caution` is a circle much like `core/info`.
	 *
	 * @var array<string, string>
	 */
	private const ICONS = array(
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
			// WordPress's icons have space around the shape, which the negative margin keeps from indenting it.
			// Only the pseudo-element counts toward specificity, so a theme's `.markdown-alert-title::before` wins.
			. ':where(.markdown-alert .markdown-alert-title)::before{content:"";display:inline-block;inline-size:1.4em;block-size:1.4em;margin-inline:-.22em .2em;vertical-align:-.34em;background-color:currentColor;mask:var(--staticberg-alert-icon) center/contain no-repeat}'
			// Forced colors would otherwise paint the shape in the page's background.
			. '@media (forced-colors:active){:where(.markdown-alert .markdown-alert-title)::before{background-color:CanvasText}}';
		foreach ( self::COLORS as $type => $color ) {
			// Mixing in the text color keeps the default readable on light and dark themes.
			$default = "color-mix(in srgb,{$color} 70%,currentColor)";
			// The icons' lines are thinner than the title's letters, so an outline thickens them. WordPress's sanitizer
			// also lowercases `viewBox`, which an SVG outside of HTML does not recognize.
			$icon = str_replace(
				array( '<svg ', ' viewbox=' ),
				array( '<svg stroke="black" stroke-width=".55" stroke-linejoin="round" ', ' viewBox=' ),
				wp_get_icon( self::ICONS[ $type ] )
			);
			$icon = rawurlencode( $icon );
			// No specificity, so any theme rule overrides these colors and icons.
			$css .= ":where(.markdown-alert-{$type}){--staticberg-alert:var(--wp--custom--staticberg--alert--{$type},{$default});--staticberg-alert-icon:url(\"data:image/svg+xml,{$icon}\")}";
		}

		return $css;
	}
}
