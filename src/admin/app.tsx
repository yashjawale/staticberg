/**
 * The Staticberg admin screen.
 */
import { Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { Card, CollapsibleCard, Link, Notice, Stack } from '@wordpress/ui';
import { Building } from './components/building';
import { DestinationForm } from './components/destination-form';
import { NotReady } from './components/not-ready';
import { ProblemSections } from './components/problem-sections';
import { Ready } from './components/ready';
import { formatTime } from './format';
import { useBuild } from './use-build';

export function App() {
	const { state, error, isStarting, start, cancel } = useBuild();
	const job = state?.job ?? null;
	const lastBuild = state?.lastBuild ?? null;
	const destinationUrl =
		job?.destinationUrl ?? lastBuild?.destinationUrl ?? '';
	const rebuild = () => start( destinationUrl );

	function view() {
		if ( ! state ) {
			return error ? null : <Spinner />;
		}
		if ( job?.status === 'running' ) {
			return (
				<>
					<Building
						job={ job }
						runsInBackground={ state.runsInBackground }
						onCancel={ cancel }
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
		const fields = (
			<DestinationForm
				initialUrl={ destinationUrl }
				isStarting={ isStarting }
				submitLabel={ __( 'Build site', 'staticberg' ) }
				onSubmit={ start }
			/>
		);
		// Before the first build the address is the one question; afterwards it is rarely changed.
		const form = destinationUrl ? (
			<CollapsibleCard.Root>
				<CollapsibleCard.Header>
					<h3>
						{ __( 'Publish to a different address', 'staticberg' ) }
					</h3>
				</CollapsibleCard.Header>
				<CollapsibleCard.Content>{ fields }</CollapsibleCard.Content>
			</CollapsibleCard.Root>
		) : (
			<Card.Root>
				<Card.Content>{ fields }</Card.Content>
			</Card.Root>
		);
		if ( job?.status === 'failed' ) {
			return (
				<>
					<NotReady
						job={ job }
						lastBuild={ lastBuild }
						isStarting={ isStarting }
						onBuild={ rebuild }
					/>
					<ProblemSections problems={ job.problems } />
					{ form }
				</>
			);
		}

		return (
			<>
				{ job?.status === 'cancelled' && (
					<Notice.Root intent="info">
						<Notice.Description>
							{ __( 'The build was cancelled.', 'staticberg' ) }
						</Notice.Description>
					</Notice.Root>
				) }
				{ lastBuild && (
					<>
						<Ready
							build={ lastBuild }
							isStarting={ isStarting }
							onBuild={ () => start( lastBuild.destinationUrl ) }
						/>
						<ProblemSections problems={ lastBuild.problems } />
					</>
				) }
				{ form }
			</>
		);
	}

	return (
		<Stack direction="column" gap="lg" className="staticberg">
			<h1>{ __( 'Staticberg', 'staticberg' ) }</h1>
			{ error && (
				<Notice.Root intent="error">
					<Notice.Description>{ error }</Notice.Description>
				</Notice.Root>
			) }
			{ view() }
		</Stack>
	);
}
