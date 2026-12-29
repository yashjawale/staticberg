/**
 * Says which GitHub plugins have a newer version, and installs one on request.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Notice } from '@wordpress/ui';
import { api } from '../api';
import type { PluginUpdatesState } from '../types';
import { UpdateNotice } from './update-notice';

type Props = {
	// A build renders with the plugins, so none is replaced meanwhile.
	isBuilding: boolean;
	// The last build no longer matches the site.
	onUpdated: () => void;
};

export function PluginUpdates( { isBuilding, onUpdated }: Props ) {
	const [ state, setState ] = useState< PluginUpdatesState | null >( null );
	// The server changes one plugin at a time.
	const [ updating, setUpdating ] = useState( '' );

	useEffect( () => {
		// The dashboard works without this answer, so a failed request shows nothing.
		api.pluginUpdates().then( setState, () => {} );
	}, [] );

	if ( ! state ) {
		return null;
	}

	return (
		<>
			{ state.error && (
				<Notice.Root intent="warning">
					<Notice.Description>
						{ sprintf(
							/* translators: %s: reason. */
							__(
								'Could not check for plugin updates. %s',
								'staticberg'
							),
							state.error
						) }
					</Notice.Description>
				</Notice.Root>
			) }
			{ state.updates.map( ( update ) => (
				<UpdateNotice
					key={ update.slug }
					update={ update }
					text={ {
						available: sprintf(
							/* translators: 1: plugin name, 2: installed tag, 3: newer tag. */
							__(
								'Plugin update available for "%1$s": %2$s → %3$s.',
								'staticberg'
							),
							update.name,
							update.current,
							update.latest
						),
						button: __( 'Update plugin', 'staticberg' ),
						buttonLabel: sprintf(
							/* translators: %s: plugin name. */
							__( 'Update plugin "%s"', 'staticberg' ),
							update.name
						),
						forbidden: __(
							'Your account cannot install plugins on this site, so it cannot be updated here.',
							'staticberg'
						),
						confirmTitle: __( 'Update the plugin?', 'staticberg' ),
						confirm: sprintf(
							/* translators: 1: theme or plugin name, 2: newer tag. */
							__(
								'This replaces "%1$s" with %2$s',
								'staticberg'
							),
							update.name,
							update.latest
						),
						updated: sprintf(
							/* translators: 1: plugin name, 2: tag such as v1.3.0. */
							__(
								'The plugin "%1$s" is now at %2$s. Build the site again, and download the site source again if you keep it in Git.',
								'staticberg'
							),
							update.name,
							update.latest
						),
						unknown: __(
							'The server did not answer, so the plugin may or may not have been updated. Reload the page to check.',
							'staticberg'
						),
					} }
					canUpdate={ state.canUpdate }
					isBlocked={
						isBuilding ||
						( updating !== '' && updating !== update.slug )
					}
					install={ async () => {
						setUpdating( update.slug );
						try {
							await api.updatePlugin(
								update.slug,
								update.latest,
								update.assetId
							);
						} finally {
							setUpdating( '' );
						}
					} }
					onUpdated={ onUpdated }
				/>
			) ) }
		</>
	);
}
