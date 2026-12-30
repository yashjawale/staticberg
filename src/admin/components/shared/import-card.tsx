/**
 * Offers to start this site from existing source, on the first run and on the Source tab.
 */
import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { Card, Stack } from '@wordpress/ui';
import type { ReactNode } from 'react';

type Props = {
	// A heading element, since its level depends on what surrounds the card.
	heading: ReactNode;
	text: string;
	// Given only while the site can take an import.
	onImport?: () => void;
};

/**
 * A card that opens the import screen, or only says why the site cannot take an import.
 *
 * @param props          Component props.
 * @param props.heading  Heading element.
 * @param props.text     What can be loaded, or why nothing can.
 * @param props.onImport Opens the import screen.
 * @return The card.
 */
export function ImportCard( { heading, text, onImport }: Props ) {
	return (
		<Card.Root>
			<Card.Content>
				<Stack direction="column" gap="md" align="flex-start">
					{ heading }
					<p>{ text }</p>
					{ onImport && (
						<Button
							variant="secondary"
							onClick={ onImport }
							__next40pxDefaultSize
						>
							{ __( 'Start from existing source', 'staticberg' ) }
						</Button>
					) }
				</Stack>
			</Card.Content>
		</Card.Root>
	);
}
