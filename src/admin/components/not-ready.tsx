/**
 * A build that did not produce a downloadable site.
 */
import { Button } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Badge, Card, Link, Stack } from '@wordpress/ui';
import { formatTime } from '../format';
import type { Job, LastBuild } from '../types';

type Props = {
	job: Job;
	lastBuild: LastBuild | null;
	isStarting: boolean;
	onBuild: () => void;
};

export function NotReady( { job, lastBuild, isStarting, onBuild }: Props ) {
	const count = job.problems.filter(
		( { category } ) => category === 'must_fix'
	).length;

	return (
		<Card.Root>
			<Card.Content>
				<Stack direction="column" gap="md" align="flex-start">
					<Badge intent="high">
						{ __( 'Not ready', 'staticberg' ) }
					</Badge>
					<h2>
						{ count > 0
							? sprintf(
									/* translators: %d: number of problems. */
									_n(
										'Fix %d problem, then build again',
										'Fix %d problems, then build again',
										count,
										'staticberg'
									),
									count
								)
							: __( 'The build did not finish', 'staticberg' ) }
					</h2>
					<p>{ job.message }</p>
					<Stack
						direction="row"
						gap="md"
						align="center"
						wrap="wrap"
					>
						<Button
							variant="primary"
							onClick={ onBuild }
							isBusy={ isStarting }
							disabled={ isStarting }
							accessibleWhenDisabled
							__next40pxDefaultSize
						>
							{ __( 'Build again', 'staticberg' ) }
						</Button>
						{ lastBuild && (
							<Link href={ lastBuild.downloadUrl }>
								{ sprintf(
									/* translators: %s: date and time. */
									__(
										'Download previous build (%s)',
										'staticberg'
									),
									formatTime( lastBuild.finishedAt )
								) }
							</Link>
						) }
					</Stack>
				</Stack>
			</Card.Content>
		</Card.Root>
	);
}
