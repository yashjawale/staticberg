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
	 * The copy button's icon in each state: the name of a file in `src/frontend/icons/`.
	 *
	 * These are unchanged files of `@wordpress/icons`. WordPress's icon registry, which PHP could ask instead, has
	 * neither the copy icon nor the small cross.
	 *
	 * @var array<string, string>
	 */
	private const ICONS = array(
		'copy'   => 'copy',
		'check'  => 'check',
		'failed' => 'close-small',
	);

	/**
	 * Registers the hooks.
	 */
	public function init(): void {
		add_action( 'init', array( $this, 'register_assets' ) );
		add_filter( 'render_block_core/code', array( $this, 'render' ) );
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
		wp_add_inline_script( self::HANDLE, 'window.staticbergCodeIcons = ' . wp_json_encode( self::icons(), JSON_HEX_TAG ) . ';', 'before' );
		$styles = dirname( __DIR__, 2 ) . '/frontend/code.css';
		wp_register_style(
			self::HANDLE,
			plugins_url( 'src/frontend/code.css', dirname( __DIR__, 3 ) . '/staticberg.php' ),
			array(),
			(string) hash_file( 'crc32b', $styles )
		);
		// Lets WordPress print so small a file inside the page instead of linking to it.
		wp_style_add_data( self::HANDLE, 'path', $styles );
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
	 * Reads the copy button's icons.
	 *
	 * @return array<string, string> SVG markup by state.
	 */
	private static function icons(): array {
		return array_map(
			static fn( string $name ): string => (string) file_get_contents( dirname( __DIR__, 2 ) . "/frontend/icons/{$name}.svg" ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a local file of the plugin.
			self::ICONS
		);
	}
}
