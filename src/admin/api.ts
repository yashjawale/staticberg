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

const PREFIX = '/staticberg/v1';

export const api = {
	status: () => apiFetch< BuildState >( { path: `${ PREFIX }/build` } ),
	// Without a URL the server builds for the saved one.
	start: ( destinationUrl?: string ) =>
		apiFetch< BuildState >( {
			path: `${ PREFIX }/build`,
			method: 'POST',
			data: destinationUrl ? { destinationUrl } : {},
		} ),
	saveSettings: ( settings: Partial< BuildState[ 'settings' ] > ) =>
		apiFetch< BuildState >( {
			path: `${ PREFIX }/settings`,
			method: 'POST',
			data: settings,
		} ),
	advance: () =>
		apiFetch< BuildState >( {
			path: `${ PREFIX }/build/advance`,
			method: 'POST',
		} ),
	source: () => apiFetch< SourceState >( { path: `${ PREFIX }/source` } ),
	createSource: ( theme?: ThemeRequest ) =>
		apiFetch< SourceState >( {
			path: `${ PREFIX }/source`,
			method: 'POST',
			data: theme ? { theme } : {},
		} ),
	installPlugin: ( data: PluginRequest ) =>
		apiFetch< { slug: string } >( {
			path: `${ PREFIX }/plugins`,
			method: 'POST',
			data,
		} ),
	cancel: () =>
		apiFetch< BuildState >( {
			path: `${ PREFIX }/build`,
			method: 'DELETE',
		} ),
	importState: () =>
		apiFetch< ImportState >( { path: `${ PREFIX }/import` } ),
	uploadSource: ( file: File ) => {
		const body = new FormData();
		body.append( 'file', file );

		return apiFetch< ImportUpload >( {
			path: `${ PREFIX }/import/upload`,
			method: 'POST',
			body,
		} );
	},
	discardUpload: () =>
		apiFetch( { path: `${ PREFIX }/import/upload`, method: 'DELETE' } ),
	installTheme: (
		id: string,
		confirmTheme: boolean,
		confirmPlugins: boolean,
		removeSampleContent: boolean
	) =>
		apiFetch( {
			path: `${ PREFIX }/import/theme`,
			method: 'POST',
			data: { id, confirmTheme, confirmPlugins, removeSampleContent },
		} ),
	importSource: ( id: string, removeSampleContent: boolean ) =>
		apiFetch( {
			path: `${ PREFIX }/import`,
			method: 'POST',
			data: { id, removeSampleContent },
		} ),
	themeUpdate: () =>
		apiFetch< ThemeUpdateState >( { path: `${ PREFIX }/theme-update` } ),
	updateTheme: ( release: string, assetId: number ) =>
		apiFetch( {
			path: `${ PREFIX }/theme-update`,
			method: 'POST',
			data: { release, assetId },
		} ),
	pluginUpdates: () =>
		apiFetch< PluginUpdatesState >( {
			path: `${ PREFIX }/plugin-updates`,
		} ),
	updatePlugin: ( slug: string, release: string, assetId: number ) =>
		apiFetch( {
			path: `${ PREFIX }/plugin-updates`,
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
