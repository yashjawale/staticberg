/**
 * Installs a plugin from a GitHub release.
 */
import { useReducer } from '@wordpress/element';
import { speak } from '@wordpress/a11y';
import { __, sprintf } from '@wordpress/i18n';
import { api, errorMessage } from '../lib/api';
import {
	INITIAL_PLUGIN_INSTALL,
	pluginInstallReducer,
	type PluginFields,
} from '../reducers/plugin-install';

/**
 * Manages the plugin form.
 *
 * @param onInstalled Called after a plugin is installed.
 * @return State of the form, and the actions.
 */
export function usePluginInstall( onInstalled: () => void ) {
	const [ form, dispatch ] = useReducer(
		pluginInstallReducer,
		INITIAL_PLUGIN_INSTALL
	);

	/** Installs and activates the plugin the form names. */
	async function install(): Promise< void > {
		dispatch( { type: 'installStarted' } );
		try {
			const result = await api.installPlugin( {
				...form.fields,
				confirm: form.isTrusted,
			} );
			const message = sprintf(
				/* translators: %s: plugin directory name. */
				__( 'The plugin "%s" is installed and active.', 'staticberg' ),
				result.slug
			);
			dispatch( { type: 'installed', message } );
			speak( message );
			onInstalled();
		} catch ( caught ) {
			const reason = errorMessage(
				caught,
				__(
					'The server did not answer, so the plugin may or may not have been installed. Reload the page to check.',
					'staticberg'
				)
			);
			dispatch( { type: 'installFailed', error: reason } );
			speak( reason, 'assertive' );
		}
	}

	return {
		...form,
		install,
		/** Shows the form. */
		open(): void {
			dispatch( { type: 'opened' } );
		},
		/** Hides the form. */
		close(): void {
			dispatch( { type: 'closed' } );
		},
		/**
		 * Takes a changed answer about the release.
		 *
		 * @param change Fields that changed.
		 */
		changeFields( change: Partial< PluginFields > ): void {
			dispatch( { type: 'fieldsChanged', change } );
		},
		/**
		 * Takes a changed confirmation of trust.
		 *
		 * @param isTrusted Whether the code is trusted.
		 */
		changeTrust( isTrusted: boolean ): void {
			dispatch( { type: 'trustChanged', isTrusted } );
		},
	};
}
