/**
 * The saved publishing address and the search opt-in.
 */
import { ToggleControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Card, Notice, Stack } from '@wordpress/ui';
import { DestinationForm } from './destination-form';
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
						<ToggleControl
							label={ __(
								'Search on the static site',
								'staticberg'
							) }
							help={ __(
								'Makes your theme’s Search block work, using Pagefind. Adds a results page at /search/. Build again after changing it.',
								'staticberg'
							) }
							checked={ search }
							disabled={ isSavingSearch }
							onChange={ async ( checked ) => {
								setIsSavingSearch( true );
								onEdit();
								await onSave( { search: checked } );
								setIsSavingSearch( false );
							} }
						/>
						{ ! searchAvailable && (
							<Notice.Root
								intent={ search ? 'warning' : 'info' }
								className="staticberg-notice"
							>
								<Notice.Description>
									{ __(
										'Pagefind was not found on this server, so a build here with search on fails. Install Pagefind, and if it is not on the server’s PATH, set STATICBERG_PAGEFIND in wp-config.php. GitHub Actions builds include it.',
										'staticberg'
									) }
								</Notice.Description>
							</Notice.Root>
						) }
					</Stack>
				</Card.Content>
			</Card.Root>
		</>
	);
}
