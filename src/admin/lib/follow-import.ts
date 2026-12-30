/**
 * Waits for an import whose request got no answer.
 */
import { __ } from '@wordpress/i18n';
import { api } from './api';
import type { ImportRun } from '../types';

export const IMPORT_CHECK_MS = 3000;
// Checks without a record of the import before deciding that the request never arrived.
const MAX_UNSEEN_CHECKS = 3;
// Unanswered checks in a row before giving up; a server that only runs one request at a time queues them.
const MAX_FAILED_CHECKS = 20;

type Outcome = {
	status: 'succeeded' | 'failed';
	// Whether the site has to be reset, or may have to be when nothing is known.
	partial: boolean;
	message: string;
};

/**
 * Asks the server about an import until it has ended.
 *
 * @param id Upload ID of the import.
 * @return How it ended, with a message unless it succeeded.
 */
export async function followImport( id: string ): Promise< Outcome > {
	let unseen = 0;
	let failures = 0;
	while ( unseen < MAX_UNSEEN_CHECKS && failures < MAX_FAILED_CHECKS ) {
		await new Promise( ( resolve ) =>
			setTimeout( resolve, IMPORT_CHECK_MS )
		);
		let run: ImportRun | null;
		try {
			run = ( await api.importState() ).import;
		} catch {
			failures++;
			continue;
		}
		failures = 0;
		if ( run?.id !== id ) {
			unseen++;
		} else if ( run.status !== 'running' ) {
			return ended( run );
		}
	}

	if ( unseen >= MAX_UNSEEN_CHECKS ) {
		return {
			status: 'failed',
			partial: false,
			message: __( 'The import did not start. Try again.', 'staticberg' ),
		};
	}

	return {
		status: 'failed',
		partial: true,
		message: __(
			'The server stopped answering, so it is not known whether the import finished. Reload the page to check before resetting anything.',
			'staticberg'
		),
	};
}

/**
 * Words how a finished run ended.
 *
 * @param run Run that is no longer running.
 * @return Outcome to show.
 */
function ended( run: ImportRun ): Outcome {
	if ( run.status === 'succeeded' ) {
		return { status: 'succeeded', partial: false, message: '' };
	}
	// A failure the server caught comes with its own message; a stopped request left none.
	let { message } = run;
	if ( ! message ) {
		message = run.partial
			? __(
					'The import stopped partway. Reset the site before trying again.',
					'staticberg'
				)
			: __(
					'The import stopped before changing anything. Try again.',
					'staticberg'
				);
	}

	return { status: 'failed', partial: run.partial, message };
}
