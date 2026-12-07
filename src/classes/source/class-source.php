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
	 * @param ContentDocument[]                                                                     $documents  Posts and pages.
	 */
	public function __construct(
		public array $settings,
		public array $categories,
		public array $tags,
		public array $media,
		public array $documents
	) {}
}
