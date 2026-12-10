<?php
/**
 * The design half of a portable source tree.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Customized templates, template parts, global styles, patterns, navigation menus, and Font Library fonts, as read from source.
 */
final readonly class DesignSource {
	/**
	 * Creates a design model.
	 *
	 * @param array<string, array{title: string, description: string, suggestion: bool, content: string}> $templates          Customized templates by slug.
	 * @param array<string, array{title: string, description: string, area: string, content: string}>     $parts              Customized template parts by slug.
	 * @param \stdClass|null                                                                              $global_styles      Global styles overrides in `theme.json` shape, or null when none are customized.
	 * @param array<int, array<string, string>>                                                           $pattern_categories Pattern categories; see {@see PatternsDocument}.
	 * @param array<int, array<string, mixed>>                                                            $patterns           Patterns; see {@see PatternsDocument}.
	 * @param array<int, array<string, string>>                                                           $menus              Navigation menus; see {@see NavigationDocument}.
	 * @param array<int, array<string, mixed>>                                                            $font_families      Installed Font Library families; see {@see FontsDocument}.
	 * @param array<string, string>                                                                       $font_files         Absolute path of each font file, by portable path (`public/design/fonts/...`).
	 */
	public function __construct(
		public array $templates = array(),
		public array $parts = array(),
		public ?\stdClass $global_styles = null,
		public array $pattern_categories = array(),
		public array $patterns = array(),
		public array $menus = array(),
		public array $font_families = array(),
		public array $font_files = array()
	) {}

	/**
	 * Lists every block markup string in the design with the source file that holds it, for checks that apply to all markup.
	 *
	 * @return array<string, string> Markup by source path. Patterns and menus share their file, so each key names the entity too.
	 */
	public function markup(): array {
		$markup = array();
		foreach ( $this->templates as $slug => $template ) {
			$markup[ TemplatesDocument::file_path( TemplatesDocument::TEMPLATE, (string) $slug ) ] = $template['content'];
		}
		foreach ( $this->parts as $slug => $part ) {
			$markup[ TemplatesDocument::file_path( TemplatesDocument::PART, (string) $slug ) ] = $part['content'];
		}
		foreach ( $this->patterns as $pattern ) {
			$markup[ PatternsDocument::PATH . ' (pattern "' . $pattern['slug'] . '")' ] = $pattern['content'];
		}
		foreach ( $this->menus as $menu ) {
			$markup[ NavigationDocument::PATH . ' (menu "' . $menu['slug'] . '")' ] = $menu['content'];
		}

		return $markup;
	}
}
