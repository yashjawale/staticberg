/**
 * Where the site stands: building, problems found, out of date, or ready.
 */
import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { Card, Link, Notice } from '@wordpress/ui';
import { formatTime } from '../format';
import type { BuildState } from '../types';
import { Building } from './building';
import { KeepInGit } from './keep-in-git';
import { NotReady } from './not-ready';
import { ProblemSections } from './problem-sections';
import { Ready } from './ready';
import { Stale } from './stale';
import { TechnicalDetails } from './technical-details';

type Props = {
	state: BuildState;
	isStarting: boolean;
	onBuild: () => void;
	onCancel: () => void;
	onOpenSource: () => void;
};

export function Overview( {
	state,
	isStarting,
	onBuild,
	onCancel,
	onOpenSource,
}: Props ) {
	const { job, lastBuild } = state;

	if ( job?.status === 'running' ) {
		return (
			<>
				<Building
					job={ job }
					runsInBackground={ state.runsInBackground }
					onCancel={ onCancel }
				/>
				{ lastBuild && (
					<Card.Root>
						<Card.Content>
							<h3>
								{ __(
									'The previous build is still available',
									'staticberg'
								) }
							</h3>
							<Link href={ lastBuild.downloadUrl }>
								{ sprintf(
									/* translators: %s: date and time. */
									__(
										'Download website files from %s',
										'staticberg'
									),
									formatTime( lastBuild.finishedAt )
								) }
							</Link>
						</Card.Content>
					</Card.Root>
				) }
			</>
		);
	}

	const isStale = !! lastBuild && lastBuild.changes.total > 0;

	return (
		<>
			{ job?.status === 'cancelled' && (
				<Notice.Root intent="info">
					<Notice.Description>
						{ __( 'The build was cancelled.', 'staticberg' ) }
					</Notice.Description>
				</Notice.Root>
			) }
			{ job?.status === 'failed' && (
				<>
					<NotReady
						job={ job }
						lastBuild={ lastBuild }
						isStarting={ isStarting }
						onBuild={ onBuild }
					/>
					<ProblemSections problems={ job.problems } />
				</>
			) }
			{ job?.status !== 'failed' && lastBuild && isStale && (
				<Stale
					build={ lastBuild }
					isStarting={ isStarting }
					onBuild={ onBuild }
				/>
			) }
			{ job?.status !== 'failed' && lastBuild && ! isStale && (
				<>
					<Ready
						build={ lastBuild }
						isStarting={ isStarting }
						onBuild={ onBuild }
					/>
					<ProblemSections problems={ lastBuild.problems } />
				</>
			) }
			{ job?.status === 'cancelled' && ! lastBuild && (
				<Card.Root>
					<Card.Content>
						<Button
							variant="primary"
							onClick={ onBuild }
							isBusy={ isStarting }
							__next40pxDefaultSize
						>
							{ __( 'Build site', 'staticberg' ) }
						</Button>
					</Card.Content>
				</Card.Root>
			) }
			{ job?.status !== 'failed' && lastBuild && (
				<KeepInGit onOpenSource={ onOpenSource } />
			) }
			<TechnicalDetails job={ job } build={ lastBuild } />
		</>
	);
}
