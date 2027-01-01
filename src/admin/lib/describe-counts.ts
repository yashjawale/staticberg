/**
 * Words what a portable source holds.
 */
import { _n, sprintf } from '@wordpress/i18n';
import type { SourceCounts } from '../types';

/**
 * Words the counts of a source.
 *
 * @param summary Counts from an export or an upload.
 * @return One phrase per kind that has items.
 */
export function describeCounts( summary: SourceCounts ): string[] {
	const counts: [ number, string ][] = [
		[
			summary.posts,
			sprintf(
				/* translators: %d: number of posts. */
				_n( '%d post', '%d posts', summary.posts, 'staticberg' ),
				summary.posts
			),
		],
		[
			summary.pages,
			sprintf(
				/* translators: %d: number of pages. */
				_n( '%d page', '%d pages', summary.pages, 'staticberg' ),
				summary.pages
			),
		],
		[
			summary.items,
			sprintf(
				/* translators: %d: number of custom post type items. */
				_n(
					'%d custom post type item',
					'%d custom post type items',
					summary.items,
					'staticberg'
				),
				summary.items
			),
		],
		[
			summary.media,
			sprintf(
				/* translators: %d: number of media files. */
				_n(
					'%d media file',
					'%d media files',
					summary.media,
					'staticberg'
				),
				summary.media
			),
		],
		[
			summary.categories + summary.tags,
			sprintf(
				/* translators: %d: number of categories and tags. */
				_n(
					'%d category or tag',
					'%d categories and tags',
					summary.categories + summary.tags,
					'staticberg'
				),
				summary.categories + summary.tags
			),
		],
		[
			summary.terms,
			sprintf(
				/* translators: %d: number of terms of custom taxonomies. */
				_n(
					'%d custom taxonomy term',
					'%d custom taxonomy terms',
					summary.terms,
					'staticberg'
				),
				summary.terms
			),
		],
		[
			summary.templates + summary.parts,
			sprintf(
				/* translators: %d: number of edited templates and template parts. */
				_n(
					'%d edited template',
					'%d edited templates',
					summary.templates + summary.parts,
					'staticberg'
				),
				summary.templates + summary.parts
			),
		],
		[
			summary.patterns,
			sprintf(
				/* translators: %d: number of patterns. */
				_n(
					'%d pattern',
					'%d patterns',
					summary.patterns,
					'staticberg'
				),
				summary.patterns
			),
		],
		[
			summary.menus,
			sprintf(
				/* translators: %d: number of menus. */
				_n( '%d menu', '%d menus', summary.menus, 'staticberg' ),
				summary.menus
			),
		],
		[
			summary.documents ?? 0,
			sprintf(
				/* translators: %d: number of Markdown documentation files. */
				_n(
					'%d document',
					'%d documents',
					summary.documents ?? 0,
					'staticberg'
				),
				summary.documents ?? 0
			),
		],
		[
			summary.fonts,
			sprintf(
				/* translators: %d: number of font families. */
				_n( '%d font', '%d fonts', summary.fonts, 'staticberg' ),
				summary.fonts
			),
		],
	];

	return counts
		.filter( ( [ count ] ) => count > 0 )
		.map( ( [ , phrase ] ) => phrase );
}
