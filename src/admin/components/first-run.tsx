/**
 * The screen before anything has been built.
 */
import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { Card, Stack } from '@wordpress/ui';
import { DestinationForm } from './destination-form';

type Props = {
	initialUrl: string;
	isStarting: boolean;
	onBuild: ( url: string ) => void;
	onOpenSource: () => void;
};

export function FirstRun( {
	initialUrl,
	isStarting,
	onBuild,
	onOpenSource,
}: Props ) {
	return (
		<Card.Root>
			<Card.Content>
				<Stack direction="column" gap="md">
					<h2>
						{ __(
							'Turn this site into static files',
							'staticberg'
						) }
					</h2>
					<p>
						{ __(
							'Staticberg builds your published pages and posts into files you can put on any web host. Drafts and private content stay out.',
							'staticberg'
						) }
					</p>
					<DestinationForm
						initialUrl={ initialUrl }
						isBusy={ isStarting }
						submitLabel={ __( 'Build site', 'staticberg' ) }
						formLabel={ __( 'Build the static site', 'staticberg' ) }
						onSubmit={ onBuild }
					/>
					<div>
						<Button variant="link" onClick={ onOpenSource }>
							{ __(
								'Set up GitHub Pages instead',
								'staticberg'
							) }
						</Button>
					</div>
				</Stack>
			</Card.Content>
		</Card.Root>
	);
}
