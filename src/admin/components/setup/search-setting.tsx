/**
 * The search opt-in, offered before the first build and on the Settings tab.
 */
import { ToggleControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Stack } from '@wordpress/ui';
import type { BuildState } from '../../types';
import { Message } from '../shared/message';

type Props = {
	search: boolean;
	searchAvailable: boolean;
	// Says what turning it on does, in words that fit the screen.
	help: string;
	onSave: (
		settings: Partial< BuildState[ 'settings' ] >
	) => Promise< boolean >;
	// Called when the choice is changed, before it is saved.
	onEdit: () => void;
	// For a screen that must wait for the choice to be saved.
	onSavingChange?: ( isSaving: boolean ) => void;
};

/**
 * A toggle for search, with a notice while this server cannot index.
 *
 * @param props                 Component props.
 * @param props.search          Whether search is on.
 * @param props.searchAvailable Whether this server can index.
 * @param props.help            What turning it on does.
 * @param props.onSave          Saves the choice.
 * @param props.onEdit          Called before saving.
 * @param props.onSavingChange  Called when saving starts and ends.
 * @return The control.
 */
export function SearchSetting( {
	search,
	searchAvailable,
	help,
	onSave,
	onEdit,
	onSavingChange,
}: Props ) {
	const [ isSaving, setIsSaving ] = useState( false );

	async function change( checked: boolean ): Promise< void > {
		setIsSaving( true );
		onSavingChange?.( true );
		onEdit();
		await onSave( { search: checked } );
		setIsSaving( false );
		onSavingChange?.( false );
	}

	return (
		<Stack direction="column" gap="md">
			<ToggleControl
				label={ __( 'Search on the static site', 'staticberg' ) }
				help={ help }
				checked={ search }
				disabled={ isSaving }
				onChange={ change }
			/>
			{ ! searchAvailable && (
				<Message intent={ search ? 'warning' : 'info' }>
					{ __(
						'Pagefind was not found on this server, so a build here with search on fails. Install Pagefind, and if it is not on the server’s PATH, set STATICBERG_PAGEFIND in wp-config.php. GitHub Actions builds include it.',
						'staticberg'
					) }
				</Message>
			) }
		</Stack>
	);
}
