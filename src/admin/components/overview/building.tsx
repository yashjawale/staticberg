/**
 * Progress of a running build.
 */
import { Button, ProgressBar } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { Badge, Card, Stack } from '@wordpress/ui';
import type { Job } from '../../types';

type Props = {
	job: Job;
	runsInBackground: boolean;
	onCancel: () => void;
};

export function Building( { job, runsInBackground, onCancel }: Props ) {
	const stages = [
		{
			stage: 'discover',
			label: __( 'Find published pages', 'staticberg' ),
		},
		{ stage: 'render', label: __( 'Render pages', 'staticberg' ) },
		{
			stage: 'validate',
			label: __( 'Check links and files', 'staticberg' ),
		},
		{ stage: 'package', label: __( 'Create the ZIP', 'staticberg' ) },
	];
	const current = stages.findIndex( ( { stage } ) => stage === job.stage );
	const headings = {
		discover: __( 'Finding published pages', 'staticberg' ),
		render: sprintf(
			/* translators: 1: number of the current page, 2: number of pages and feeds. */
			__( 'Rendering page %1$d of %2$d', 'staticberg' ),
			Math.min( job.done + 1, job.total ),
			job.total
		),
		validate: __( 'Checking links and files', 'staticberg' ),
		package: __( 'Creating the ZIP', 'staticberg' ),
	};

	return (
		<Card.Root>
			<Card.Content>
				<Stack direction="column" gap="md" align="flex-start">
					<Badge intent="informational">
						{ __( 'Building', 'staticberg' ) }
					</Badge>
					<h2>{ headings[ job.stage ] }</h2>
					<p>
						{ runsInBackground
							? __(
									'You can leave this page. The build carries on, and the result will be here when you return.',
									'staticberg'
								)
							: __(
									'Keep this page open. This site does not run scheduled tasks, so the build pauses when you leave.',
									'staticberg'
								) }
					</p>
					<ProgressBar
						className="staticberg-progress"
						value={
							job.total > 0
								? ( job.done / job.total ) * 100
								: undefined
						}
						aria-label={ __( 'Build progress', 'staticberg' ) }
					/>
					{ job.current && (
						<p className="staticberg-path">
							{ sprintf(
								/* translators: %s: address of the page being rendered. */
								__( 'Now: %s', 'staticberg' ),
								job.current
							) }
						</p>
					) }
					<ol className="staticberg-stages">
						{ stages.map( ( { stage, label }, index ) => (
							<li
								key={ stage }
								className={
									index < current ? 'is-done' : undefined
								}
								aria-current={
									index === current ? 'step' : undefined
								}
							>
								{ label }
							</li>
						) ) }
					</ol>
					<Button
						variant="secondary"
						onClick={ onCancel }
						disabled={ job.cancelRequested }
						accessibleWhenDisabled
						__next40pxDefaultSize
					>
						{ job.cancelRequested
							? __( 'Cancelling…', 'staticberg' )
							: __( 'Cancel build', 'staticberg' ) }
					</Button>
				</Stack>
			</Card.Content>
		</Card.Root>
	);
}
