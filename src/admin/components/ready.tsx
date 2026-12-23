/**
 * The finished, checked site.
 */
import { Button } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Badge, Card, Stack } from '@wordpress/ui';
import { formatSize, formatTime } from '../format';
import type { LastBuild } from '../types';

type Props = {
	build: LastBuild;
	isStarting: boolean;
	onBuild: () => void;
};

export function Ready( { build, isStarting, onBuild }: Props ) {
	return (
		<Card.Root>
			<Card.Content>
				<Stack direction="column" gap="md" align="flex-start">
					<Badge intent="stable">
						{ __( 'Ready to publish', 'staticberg' ) }
					</Badge>
					<h2>
						{ __( 'Your site is built and checked', 'staticberg' ) }
					</h2>
					<p>
						{ __(
							'No broken links or missing files were found.',
							'staticberg'
						) }
					</p>
					<dl className="staticberg-summary">
						<dt>{ __( 'Built', 'staticberg' ) }</dt>
						<dd>{ formatTime( build.finishedAt ) }</dd>
						<dt>{ __( 'Contents', 'staticberg' ) }</dt>
						<dd>
							{ sprintf(
								/* translators: 1: number of pages, 2: size of the download. */
								_n(
									'%1$d page, %2$s',
									'%1$d pages, %2$s',
									build.pageCount,
									'staticberg'
								),
								build.pageCount,
								formatSize( build.bytes )
							) }
						</dd>
						<dt>{ __( 'Address', 'staticberg' ) }</dt>
						<dd>{ build.destinationUrl }</dd>
					</dl>
					<Stack direction="row" gap="sm" wrap="wrap">
						<Button
							variant="primary"
							href={ build.downloadUrl }
							__next40pxDefaultSize
						>
							{ __( 'Download website files', 'staticberg' ) }
						</Button>
						<Button
							variant="secondary"
							onClick={ onBuild }
							isBusy={ isStarting }
							disabled={ isStarting }
							accessibleWhenDisabled
							__next40pxDefaultSize
						>
							{ __( 'Build again', 'staticberg' ) }
						</Button>
					</Stack>
				</Stack>
			</Card.Content>
		</Card.Root>
	);
}
