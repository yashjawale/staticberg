/**
 * Says when the theme's repository has a newer version, and installs it on request.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Notice } from '@wordpress/ui';
import { api } from '../api';
import type { ThemeUpdateState } from '../types';
import { UpdateNotice } from './update-notice';

type Props = {
	// A build renders with the theme, so it is not replaced meanwhile.
	isBuilding: boolean;
	// The last build no longer matches the site.
	onUpdated: () => void;
};

export function ThemeUpdate( { isBuilding, onUpdated }: Props ) {
	const [ state, setState ] = useState< ThemeUpdateState | null >( null );

	useEffect( () => {
		// The dashboard works without this answer, so a failed request shows nothing.
		api.themeUpdate().then( setState, () => {} );
	}, [] );

	if ( state?.error ) {
		return (
			<Notice.Root intent="warning">
				<Notice.Description>
					{ sprintf(
						/* translators: %s: reason. */
						__(
							'Could not check for a theme update. %s',
							'staticberg'
						),
						state.error
					) }
				</Notice.Description>
			</Notice.Root>
		);
	}
	const update = state?.update;
	if ( ! update ) {
		return null;
	}

	return (
		<UpdateNotice
			update={ update }
			text={ {
				available: sprintf(
					/* translators: 1: theme name, 2: installed release tag, 3: newer release tag. */
					__(
						'Theme update available for "%1$s": %2$s → %3$s.',
						'staticberg'
					),
					update.name,
					update.current,
					update.latest
				),
				button: __( 'Update theme', 'staticberg' ),
				forbidden: __(
					'Your account cannot install themes on this site, so it cannot be updated here.',
					'staticberg'
				),
				confirmTitle: __( 'Update the theme?', 'staticberg' ),
				confirm: sprintf(
					/* translators: 1: theme or plugin name, 2: newer tag. */
					__( 'This replaces "%1$s" with %2$s', 'staticberg' ),
					update.name,
					update.latest
				),
				updated: sprintf(
					/* translators: 1: theme name, 2: tag such as v1.3.0. */
					__(
						'The theme "%1$s" is now at %2$s. Build the site again, and download the site source again if you keep it in Git.',
						'staticberg'
					),
					update.name,
					update.latest
				),
				unknown: __(
					'The server did not answer, so the theme may or may not have been updated. Reload the page to check.',
					'staticberg'
				),
			} }
			canUpdate={ state.canUpdate }
			isBlocked={ isBuilding }
			install={ () => api.updateTheme( update.latest, update.assetId ) }
			onUpdated={ onUpdated }
		/>
	);
}
