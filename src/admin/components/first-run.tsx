/**
 * The screen before anything has been built.
 */
import { Button } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Card, Notice, Stack } from '@wordpress/ui';
import { DestinationForm } from './destination-form';
import { SearchSetting } from './search-setting';
import type { BuildState } from '../types';

type Props = {
	initialUrl: string;
	search: boolean;
	searchAvailable: boolean;
	onSave: (
		settings: Partial< BuildState[ 'settings' ] >
	) => Promise< boolean >;
	isStarting: boolean;
	onBuild: ( url: string ) => void;
	onEdit: () => void;
	onOpenSource: () => void;
	// Given only while the site can take an import.
	onImport?: () => void;
	// An import that still runs or stopped partway, which the person has to know about.
	importNotice?: string;
};

export function FirstRun( {
	initialUrl,
	search,
	searchAvailable,
	onSave,
	isStarting,
	onBuild,
	onEdit,
	onOpenSource,
	onImport,
	importNotice,
}: Props ) {
	const [ isSavingSearch, setIsSavingSearch ] = useState( false );

	return (
		<>
			{ importNotice && (
				<Notice.Root intent="warning" className="staticberg-notice">
					<Notice.Description>{ importNotice }</Notice.Description>
				</Notice.Root>
			) }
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
							// A build started while the choice is being saved might not see it.
							isBusy={ isStarting || isSavingSearch }
							submitLabel={ __( 'Build site', 'staticberg' ) }
							formLabel={ __(
								'Build the static site',
								'staticberg'
							) }
							onSubmit={ onBuild }
							onChange={ onEdit }
						>
							<SearchSetting
								search={ search }
								searchAvailable={ searchAvailable }
								isSaving={ isSavingSearch }
								help={ __(
									'Makes your theme’s Search block work, using Pagefind. Adds a results page at /search/.',
									'staticberg'
								) }
								onChange={ async ( checked ) => {
									setIsSavingSearch( true );
									onEdit();
									await onSave( { search: checked } );
									setIsSavingSearch( false );
								} }
							/>
						</DestinationForm>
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
			{ onImport && (
				<Card.Root>
					<Card.Content>
						<Stack direction="column" gap="md" align="flex-start">
							<h3>
								{ __(
									'Already have a Staticberg site?',
									'staticberg'
								) }
							</h3>
							<p>
								{ __(
									'This WordPress site is empty, so you can load one from its source files.',
									'staticberg'
								) }
							</p>
							<Button
								variant="secondary"
								onClick={ onImport }
								__next40pxDefaultSize
							>
								{ __(
									'Start from existing source',
									'staticberg'
								) }
							</Button>
						</Stack>
					</Card.Content>
				</Card.Root>
			) }
		</>
	);
}
