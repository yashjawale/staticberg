/**
 * Keeps track of whether this site can take an import, and of one that still runs.
 */
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { api } from '../lib/api';
import { IMPORT_CHECK_MS } from '../lib/follow-import';
import type { ImportState } from '../types';

/**
 * Loads the import state and refreshes it when it may have changed.
 *
 * @param view        Names the state of the build; a change of it asks again.
 * @param isImporting Whether the import screen is open, which follows its import itself.
 * @return The state, null until known, and whether an import runs or stopped partway.
 */
export function useImportState( view: string, isImporting: boolean ) {
	const [ importState, setImportState ] = useState< ImportState | null >(
		null
	);
	const [ checks, setChecks ] = useState( 0 );
	const status = importState?.import?.status;

	// Whether import is possible changes with the site's content, and while a build runs.
	useEffect( () => {
		if ( isImporting ) {
			return;
		}
		api.importState()
			.then( setImportState )
			.catch( () =>
				setImportState( {
					available: false,
					reason: __(
						'Whether this site can take an import could not be checked. Reload the page.',
						'staticberg'
					),
					sampleContent: false,
					maxUploadBytes: 0,
					import: null,
				} )
			);
	}, [ view, isImporting, checks ] );

	// An import that began before this page was loaded finishes without telling it, so look again.
	useEffect( () => {
		if ( isImporting || status !== 'running' ) {
			return;
		}
		const timer = setTimeout(
			() => setChecks( ( count ) => count + 1 ),
			IMPORT_CHECK_MS
		);

		return () => clearTimeout( timer );
	}, [ importState, status, isImporting ] );

	return {
		importState,
		isImportNews: status === 'running' || !! importState?.import?.partial,
	};
}
