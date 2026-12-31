<?php
/**
 * A fully read and validated portable source tree.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Everything import needs, already checked so that a failure cannot happen halfway through a site.
 */
final readonly class Source {
	/**
	 * Creates a source model.
	 *
	 * @param array<string, mixed>                                                                  $settings   Normalized site settings; see {@see SiteSettingsDocument}.
	 * @param array<int, array<string, string>>                                                     $categories Category terms; see {@see TaxonomiesDocument}.
	 * @param array<int, array<string, string>>                                                     $tags       Tag terms.
	 * @param array<string, array{file: string, alt: string, caption: string, description: string}> $media Uploaded files by portable media path (`public/media/...`), with the absolute path of each file.
	 * @param ContentDocument[]                                                                     $documents  Posts, pages, and custom post type items.
	 * @param ThemeDeclaration                                                                      $theme      Declared theme.
	 * @param array<string, string>                                                                 $theme_files Local theme files by theme-relative path; empty for other theme sources.
	 * @param DesignSource                                                                          $design     Customized templates, parts, global styles, patterns, and navigation menus.
	 * @param DocsSource                                                                            $docs       Markdown documentation sections.
	 * @param string                                                                                $destination Public address the site is published at; empty when the source does not give one.
	 * @param bool                                                                                  $search Whether the published site has search.
	 * @param PluginDeclaration[]                                                                   $plugins Declared plugins in slug order.
	 * @param array<string, array<int, array<string, string>>>                                      $taxonomies Terms of custom taxonomies, by taxonomy.
	 */
	public function __construct(
		public array $settings,
		public array $categories,
		public array $tags,
		public array $media,
		public array $documents,
		public ThemeDeclaration $theme,
		public array $theme_files = array(),
		public DesignSource $design = new DesignSource(),
		public DocsSource $docs = new DocsSource(),
		public string $destination = '',
		public bool $search = false,
		public array $plugins = array(),
		public array $taxonomies = array()
	) {}
}
