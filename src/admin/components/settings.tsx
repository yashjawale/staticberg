/**
 * The saved publishing address and the search opt-in.
 */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Card, Notice, Stack } from '@wordpress/ui';
import { DestinationForm } from './destination-form';
import { SearchSetting } from './search-setting';
import type { BuildState } from '../types';

type Props = {
	destinationUrl: string;
	search: boolean;
	searchAvailable: boolean;
	onSave: (
		settings: Partial< BuildState[ 'settings' ] >
	) => Promise< boolean >;
	onEdit: () => void;
};

export function Settings( {
	destinationUrl,
	search,
	searchAvailable,
	onSave,
	onEdit,
}: Props ) {
	const [ isSaving, setIsSaving ] = useState( false );
	const [ isSaved, setIsSaved ] = useState( false );
	const [ isSavingSearch, setIsSavingSearch ] = useState( false );

	return (
		<>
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
								setIsSaved(
									await onSave( { destinationUrl: url } )
								);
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
			<Card.Root>
				<Card.Content>
					<Stack direction="column" gap="md">
						<h2>{ __( 'Search', 'staticberg' ) }</h2>
						<SearchSetting
							search={ search }
							searchAvailable={ searchAvailable }
							isSaving={ isSavingSearch }
							help={ __(
								'Makes your theme’s Search block work, using Pagefind. Adds a results page at /search/. Build again after changing it.',
								'staticberg'
							) }
							onChange={ async ( checked ) => {
								setIsSavingSearch( true );
								onEdit();
								await onSave( { search: checked } );
								setIsSavingSearch( false );
							} }
						/>
					</Stack>
				</Card.Content>
			</Card.Root>
		</>
	);
}
