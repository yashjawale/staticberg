/**
 * Points from a finished build to the Source tab.
 */
import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { Card, Stack } from '@wordpress/ui';

export function KeepInGit( { onOpenSource }: { onOpenSource: () => void } ) {
	return (
		<Card.Root>
			<Card.Content>
				<Stack direction="column" gap="md" align="flex-start">
					<h3>{ __( 'Keep the site in Git?', 'staticberg' ) }</h3>
					<p>
						{ __(
							'Site source is the editable version of your content and design, not the files you upload to a host.',
							'staticberg'
						) }
					</p>
					<Button
						variant="secondary"
						onClick={ onOpenSource }
						__next40pxDefaultSize
					>
						{ __(
							'Save site source or set up GitHub Pages',
							'staticberg'
						) }
					</Button>
				</Stack>
			</Card.Content>
		</Card.Root>
	);
}
