/**
 * Calls to the Staticberg REST endpoints. WordPress adds the REST nonce to each.
 */
import apiFetch from '@wordpress/api-fetch';
import type { BuildState, SourceState, ThemeRequest } from './types';

const PATH = '/staticberg/v1/build';
const SETTINGS_PATH = '/staticberg/v1/settings';
const SOURCE_PATH = '/staticberg/v1/source';

export const api = {
	status: () => apiFetch< BuildState >( { path: PATH } ),
	// Without a URL the server builds for the saved one.
	start: ( destinationUrl?: string ) =>
		apiFetch< BuildState >( {
			path: PATH,
			method: 'POST',
			data: destinationUrl ? { destinationUrl } : {},
		} ),
	saveSettings: ( destinationUrl: string ) =>
		apiFetch< BuildState >( {
			path: SETTINGS_PATH,
			method: 'POST',
			data: { destinationUrl },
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
	cancel: () =>
		apiFetch< BuildState >( { path: PATH, method: 'DELETE' } ),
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
