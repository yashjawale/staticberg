/**
 * The saved publishing address.
 */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Card, Notice, Stack } from '@wordpress/ui';
import { DestinationForm } from './destination-form';

type Props = {
	destinationUrl: string;
	onSave: ( url: string ) => Promise< boolean >;
	onEdit: () => void;
};

export function Settings( { destinationUrl, onSave, onEdit }: Props ) {
	const [ isSaving, setIsSaving ] = useState( false );
	const [ isSaved, setIsSaved ] = useState( false );

	return (
		<Card.Root>
			<Card.Content>
				<Stack direction="column" gap="md">
					<h2>{ __( 'Website address', 'staticberg' ) }</h2>
					<p>
						{ __(
							'Links, feeds, and the sitemap are written for this address. Build again after changing it.',
							'staticberg'
						) }
					</p>
					<DestinationForm
						initialUrl={ destinationUrl }
						isBusy={ isSaving }
						submitLabel={ __( 'Save', 'staticberg' ) }
						formLabel={ __( 'Settings', 'staticberg' ) }
						onChange={ () => {
							setIsSaved( false );
							onEdit();
						} }
						onSubmit={ async ( url ) => {
							setIsSaving( true );
							setIsSaved( await onSave( url ) );
							setIsSaving( false );
						} }
					/>
					{ isSaved && (
						<Notice.Root intent="success">
							<Notice.Description>
								{ __( 'Settings saved.', 'staticberg' ) }
							</Notice.Description>
						</Notice.Root>
					) }
				</Stack>
			</Card.Content>
		</Card.Root>
	);
}
