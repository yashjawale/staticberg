<?php
/**
 * Highlighting and a copy button for code blocks that name a language.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Traits\Singleton;

/**
 * Enhances core's code block as it is shown; the saved block stays an ordinary one.
 *
 * The language is the `language-*` class Markdown import and the editor control put on the block. One on the
 * `code` element, as hand-written HTML has it, is read too.
 */
final class CodeBlocks {
	use Singleton;

	/**
	 * Handle of the script and styles.
	 *
	 * @var string
	 */
	private const HANDLE = 'staticberg-code';

	/**
	 * Kinds of token, their default color, and the highlighter's classes for them.
	 *
	 * Mixing in the text color keeps the colors readable on light and dark themes.
	 *
	 * @var array<string, array{string, string[]}>
	 */
	private const COLORS = array(
		'keyword'  => array( 'color-mix(in srgb,#cf222e 70%,currentColor)', array( 'hl-keyword' ) ),
		'string'   => array( 'color-mix(in srgb,#0969da 70%,currentColor)', array( 'hl-value' ) ),
		'number'   => array( 'color-mix(in srgb,#8250df 70%,currentColor)', array( 'hl-number', 'hl-literal' ) ),
		'type'     => array( 'color-mix(in srgb,#9a6700 70%,currentColor)', array( 'hl-type', 'hl-generic', 'hl-attribute' ) ),
		'property' => array( 'color-mix(in srgb,#1a7f37 70%,currentColor)', array( 'hl-property', 'hl-variable' ) ),
		'comment'  => array( 'color-mix(in srgb,currentColor 65%,transparent)', array( 'hl-comment' ) ),
		'addition' => array( 'color-mix(in srgb,#1a7f37 70%,currentColor)', array( 'hl-addition' ) ),
		'deletion' => array( 'color-mix(in srgb,#cf222e 70%,currentColor)', array( 'hl-deletion' ) ),
	);

	/**
	 * Registers the hooks.
	 */
	public function init(): void {
		add_action( 'init', array( $this, 'register_assets' ) );
		add_filter( 'render_block_core/code', array( $this, 'render' ) );
		add_action( 'enqueue_block_assets', array( $this, 'enqueue_editor_styles' ) );
	}

	/**
	 * Registers the script and styles, which are loaded only where a code block with a language is shown.
	 */
	public function register_assets(): void {
		$file = dirname( __DIR__, 2 ) . '/frontend/code.js';
		wp_register_script(
			self::HANDLE,
			plugins_url( 'src/frontend/code.js', dirname( __DIR__, 3 ) . '/staticberg.php' ),
			array(),
			// From the contents, so two builds of one plugin write the same address.
			(string) hash_file( 'crc32b', $file ),
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);
		wp_register_style( self::HANDLE, false, array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- The styles are inline, so there is no file to version.
		wp_add_inline_style( self::HANDLE, self::css() );
	}

	/**
	 * Gives the editor's canvas the colors of the tokens the editor script marks.
	 */
	public function enqueue_editor_styles(): void {
		if ( ! is_admin() ) {
			return;
		}
		wp_register_style( self::HANDLE . '-editor', false, array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- The styles are inline, so there is no file to version.
		wp_add_inline_style( self::HANDLE . '-editor', self::editor_css() );
		wp_enqueue_style( self::HANDLE . '-editor' );
	}

	/**
	 * Highlights a code block that names a language, and marks it for the copy button.
	 *
	 * @param string $content Rendered block.
	 * @return string The block, unchanged when it names no language or in a feed.
	 */
	public function render( string $content ): string {
		if ( is_feed() ) {
			return $content;
		}

		$tags = new \WP_HTML_Tag_Processor( $content );
		if ( ! $tags->next_tag( 'PRE' ) ) {
			return $content;
		}
		$classes = (string) $tags->get_attribute( 'class' );
		if ( $tags->next_tag( 'CODE' ) ) {
			$classes .= ' ' . $tags->get_attribute( 'class' );
		}
		if ( ! preg_match( '/(?:^|\s)language-(\S+)/', $classes, $language ) ) {
			return $content;
		}

		// The tag processor cannot replace what is inside an element, so the text is cut out by position.
		if ( preg_match( '#\A(.*?<code[^>]*>)(.*)(</code>\s*</pre>.*)\z#s', $content, $parts ) ) {
			$highlighted = CodeHighlighter::highlight( $parts[2], strtolower( $language[1] ) );
			if ( null !== $highlighted ) {
				$content = $parts[1] . $highlighted . $parts[3];
			}
		}

		$tags = new \WP_HTML_Tag_Processor( $content );
		$tags->next_tag( 'PRE' );
		$tags->add_class( 'staticberg-code' );
		// The script has no translations of its own.
		$tags->set_attribute( 'data-copy', __( 'Copy', 'staticberg' ) );
		$tags->set_attribute( 'data-copied', __( 'Copied', 'staticberg' ) );
		$tags->set_attribute( 'data-copy-failed', __( 'Copy failed', 'staticberg' ) );

		wp_enqueue_script( self::HANDLE );
		wp_enqueue_style( self::HANDLE );

		return $tags->get_updated_html();
	}

	/**
	 * Gets the styles of the colors and the copy button.
	 *
	 * A theme sets `settings.custom.staticberg.code` in `theme.json` to change a color.
	 *
	 * @return string CSS.
	 */
	private static function css(): string {
		$css = 'pre.staticberg-code{position:relative}'
			// Room beside the code for the button, added only once the script has put one there. The code, not the block,
			// scrolls where a theme does not wrap lines, so the button stays in its corner.
			. 'pre.staticberg-code.has-copy-button{min-block-size:3em}pre.staticberg-code.has-copy-button>code{display:block;overflow-x:auto;margin-inline-end:2em}'
			. '.staticberg-code__copy{position:absolute;inset-block-start:.5em;inset-inline-end:.5em;display:grid;place-items:center;inline-size:2em;block-size:2em;padding:0;font:inherit;color:inherit;background:transparent;border:1px solid color-mix(in srgb,currentColor 40%,transparent);border-radius:4px;cursor:pointer}'
			. '.staticberg-code__copy:hover{background:color-mix(in srgb,currentColor 10%,transparent)}'
			// The icons share one place, and the state picks the one that shows.
			. '.staticberg-code__icon{grid-area:1/1;inline-size:1.25em;block-size:1.25em}'
			. '.staticberg-code__icon--check,.staticberg-code__icon--failed,.is-copied .staticberg-code__icon--copy,.is-failed .staticberg-code__icon--copy{opacity:0;transform:scale(.5)}'
			. '.is-copied .staticberg-code__icon--check,.is-failed .staticberg-code__icon--failed{opacity:1;transform:none}'
			// A dash as long as the path, moved out of view and then drawn in.
			. '.staticberg-code__icon--check path{stroke-dasharray:1;stroke-dashoffset:1}'
			. '.is-copied .staticberg-code__icon--check path{stroke-dashoffset:0}'
			. '@media (prefers-reduced-motion:no-preference){.staticberg-code__icon{transition:opacity .12s,transform .12s}.is-copied .staticberg-code__icon--check path{transition:stroke-dashoffset .18s ease .05s}}'
			. '.staticberg-code__status{position:absolute;inline-size:1px;block-size:1px;overflow:hidden;clip-path:inset(50%);white-space:nowrap}';
		foreach ( self::COLORS as $kind => list( $color, $classes ) ) {
			// No specificity, so any theme rule overrides these colors.
			$css .= ':where(.staticberg-code .' . implode( ',.staticberg-code .', $classes ) . "){color:var(--wp--custom--staticberg--code--{$kind},{$color})}";
		}

		return $css;
	}

	/**
	 * Gets the colors for the editor, which marks ranges of the editable text rather than adding spans to it.
	 *
	 * @return string CSS.
	 */
	private static function editor_css(): string {
		$css = '';
		foreach ( self::COLORS as $kind => list( $color, $classes ) ) {
			// `currentColor` in a highlight is not the block's text color, so the script passes that on.
			$color = str_replace( 'currentColor', 'var(--staticberg-code-text,currentColor)', $color );
			$css  .= '::highlight(staticberg-' . implode( '),::highlight(staticberg-', $classes ) . "){color:var(--wp--custom--staticberg--code--{$kind},{$color})}";
		}

		return $css;
	}
}
