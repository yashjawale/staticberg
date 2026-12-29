/**
 * Calls to the Staticberg REST endpoints. WordPress adds the REST nonce to each.
 */
import apiFetch from '@wordpress/api-fetch';
import type {
	BuildState,
	ImportState,
	ImportUpload,
	PluginRequest,
	PluginUpdatesState,
	SourceState,
	ThemeRequest,
	ThemeUpdateState,
} from './types';

const PATH = '/staticberg/v1/build';
const SETTINGS_PATH = '/staticberg/v1/settings';
const SOURCE_PATH = '/staticberg/v1/source';
const IMPORT_PATH = '/staticberg/v1/import';
const THEME_UPDATE_PATH = '/staticberg/v1/theme-update';
const PLUGINS_PATH = '/staticberg/v1/plugins';
const PLUGIN_UPDATES_PATH = '/staticberg/v1/plugin-updates';

export const api = {
	status: () => apiFetch< BuildState >( { path: PATH } ),
	// Without a URL the server builds for the saved one.
	start: ( destinationUrl?: string ) =>
		apiFetch< BuildState >( {
			path: PATH,
			method: 'POST',
			data: destinationUrl ? { destinationUrl } : {},
		} ),
	saveSettings: ( settings: Partial< BuildState[ 'settings' ] > ) =>
		apiFetch< BuildState >( {
			path: SETTINGS_PATH,
			method: 'POST',
			data: settings,
		} ),
	advance: () =>
		apiFetch< BuildState >( {
			path: `${ PATH }/advance`,
			method: 'POST',
		} ),
	source: () => apiFetch< SourceState >( { path: SOURCE_PATH } ),
	createSource: ( theme?: ThemeRequest ) =>
		apiFetch< SourceState >( {
			path: SOURCE_PATH,
			method: 'POST',
			data: theme ? { theme } : {},
		} ),
	installPlugin: ( data: PluginRequest ) =>
		apiFetch< { slug: string } >( {
			path: PLUGINS_PATH,
			method: 'POST',
			data,
		} ),
	cancel: () => apiFetch< BuildState >( { path: PATH, method: 'DELETE' } ),
	importState: () => apiFetch< ImportState >( { path: IMPORT_PATH } ),
	uploadSource: ( file: File ) => {
		const body = new FormData();
		body.append( 'file', file );

		return apiFetch< ImportUpload >( {
			path: `${ IMPORT_PATH }/upload`,
			method: 'POST',
			body,
		} );
	},
	discardUpload: () =>
		apiFetch( { path: `${ IMPORT_PATH }/upload`, method: 'DELETE' } ),
	installTheme: (
		id: string,
		confirmTheme: boolean,
		confirmPlugins: boolean,
		removeSampleContent: boolean
	) =>
		apiFetch( {
			path: `${ IMPORT_PATH }/theme`,
			method: 'POST',
			data: { id, confirmTheme, confirmPlugins, removeSampleContent },
		} ),
	importSource: ( id: string, removeSampleContent: boolean ) =>
		apiFetch( {
			path: IMPORT_PATH,
			method: 'POST',
			data: { id, removeSampleContent },
		} ),
	themeUpdate: () =>
		apiFetch< ThemeUpdateState >( { path: THEME_UPDATE_PATH } ),
	updateTheme: ( release: string, assetId: number ) =>
		apiFetch( {
			path: THEME_UPDATE_PATH,
			method: 'POST',
			data: { release, assetId },
		} ),
	pluginUpdates: () =>
		apiFetch< PluginUpdatesState >( { path: PLUGIN_UPDATES_PATH } ),
	updatePlugin: ( slug: string, release: string, assetId: number ) =>
		apiFetch( {
			path: PLUGIN_UPDATES_PATH,
			method: 'POST',
			data: { slug, release, assetId },
		} ),
};

/**
 * Reads the message of a failed request.
 *
 * @param error    Value a request was rejected with.
 * @param fallback Message for a failure without one.
 * @return Message to show.
 */
export function errorMessage( error: unknown, fallback: string ): string {
	const message = ( error as { message?: unknown } | null )?.message;
	const code = ( error as { code?: unknown } | null )?.code;

	// apiFetch's own messages for a lost connection or a non-JSON answer are not actionable.
	return typeof message === 'string' &&
		typeof code === 'string' &&
		code.startsWith( 'staticberg_' )
		? message
		: fallback;
}
