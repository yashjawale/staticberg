/**
 * What a source download holds, and the link to it.
 */
import { Button } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Notice, Stack } from '@wordpress/ui';
import { formatTime } from '../format';
import type { SourceState } from '../types';

type Props = {
	download: NonNullable< SourceState[ 'download' ] >;
	summary: SourceState[ 'summary' ];
};

/**
 * Words the counts of an export.
 *
 * @param summary Counts from the exporter.
 * @return One phrase per kind that has items.
 */
function describeCounts(
	summary: NonNullable< SourceState[ 'summary' ] >
): string[] {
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
			summary.media,
			sprintf(
				/* translators: %d: number of media files. */
				_n( '%d media file', '%d media files', summary.media, 'staticberg' ),
				summary.media
			),
		],
		[
			summary.categories + summary.tags,
			sprintf(
				/* translators: %d: number of categories and tags. */
				_n( '%d category or tag', '%d categories and tags', summary.categories + summary.tags, 'staticberg' ),
				summary.categories + summary.tags
			),
		],
		[
			summary.templates + summary.parts,
			sprintf(
				/* translators: %d: number of edited templates and template parts. */
				_n( '%d edited template', '%d edited templates', summary.templates + summary.parts, 'staticberg' ),
				summary.templates + summary.parts
			),
		],
		[
			summary.patterns,
			sprintf(
				/* translators: %d: number of patterns. */
				_n( '%d pattern', '%d patterns', summary.patterns, 'staticberg' ),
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

export function SourceSummary( { download, summary }: Props ) {
	return (
		<Stack direction="column" gap="sm" align="flex-start">
			{ summary && <p>{ describeCounts( summary ).join( ', ' ) }</p> }
			{ summary?.warnings.map( ( warning ) => (
				<Notice.Root
					intent="warning"
					className="staticberg-notice"
					key={ warning }
				>
					<Notice.Description>{ warning }</Notice.Description>
				</Notice.Root>
			) ) }
			<Button
				variant="secondary"
				href={ download.url }
				__next40pxDefaultSize
			>
				{ sprintf(
					/* translators: %s: date and time. */
					__( 'Download site source (%s)', 'staticberg' ),
					formatTime( download.createdAt )
				) }
			</Button>
		</Stack>
	);
}
