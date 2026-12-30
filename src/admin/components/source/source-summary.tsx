/**
 * What a source download holds, and the link to it.
 */
import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { Notice, Stack } from '@wordpress/ui';
import { describeCounts } from '../../lib/describe-counts';
import { formatTime } from '../../lib/format';
import type { SourceState } from '../../types';

type Props = {
	download: NonNullable< SourceState[ 'download' ] >;
	summary: SourceState[ 'summary' ];
};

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
