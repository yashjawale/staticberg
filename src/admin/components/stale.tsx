/**
 * The site changed after the last successful build.
 */
import { Button } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Badge, Card, Link, Stack } from '@wordpress/ui';
import { formatTime } from '../format';
import type { LastBuild } from '../types';

type Props = {
	build: LastBuild;
	isStarting: boolean;
	onBuild: () => void;
};

export function Stale( { build, isStarting, onBuild }: Props ) {
	const { total, items } = build.changes;

	return (
		<Card.Root>
			<Card.Content>
				<Stack direction="column" gap="md" align="flex-start">
					<Badge intent="medium">
						{ __( 'Out of date', 'staticberg' ) }
					</Badge>
					<h2>
						{ __(
							'Your site has changed since the last build',
							'staticberg'
						) }
					</h2>
					<p>
						{ __(
							'Build again to include these changes.',
							'staticberg'
						) }
					</p>
					<ul className="staticberg-problems staticberg-changes">
						{ items.map( ( item, index ) => (
							<li key={ index }>
								<div>
									<strong>{ item.title }</strong>
									{ item.detail }
								</div>
								{ item.time > 0 && (
									<span>{ formatTime( item.time ) }</span>
								) }
							</li>
						) ) }
					</ul>
					{ total > items.length && (
						<p>
							{ sprintf(
								/* translators: %d: number of changes not listed. */
								_n(
									'And %d more change.',
									'And %d more changes.',
									total - items.length,
									'staticberg'
								),
								total - items.length
							) }
						</p>
					) }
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
							{ __( 'Build site', 'staticberg' ) }
						</Button>
						<Link href={ build.downloadUrl }>
							{ sprintf(
								/* translators: %s: date and time. */
								__(
									'Download last build (%s)',
									'staticberg'
								),
								formatTime( build.finishedAt )
							) }
						</Link>
					</Stack>
				</Stack>
			</Card.Content>
		</Card.Root>
	);
}
