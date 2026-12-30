/**
 * State of the build as the screen knows it, with the last error and a start in flight.
 */
import type { BuildState } from '../types';

export type BuildScreen = {
	// Null until the server first answers.
	state: BuildState | null;
	error: string;
	isStarting: boolean;
};

export type BuildAction =
	// An answer that says nothing about an error on screen.
	| { type: 'received'; state: BuildState }
	// A progress answer, which shows the server is back.
	| { type: 'advanced'; state: BuildState }
	| { type: 'failed'; error: string }
	| { type: 'errorCleared' }
	| { type: 'startRequested' }
	| { type: 'started'; state: BuildState }
	| { type: 'startFailed'; error: string };

export const INITIAL_BUILD: BuildScreen = {
	state: null,
	error: '',
	isStarting: false,
};

/**
 * Applies what happened to the build screen.
 *
 * @param current State before.
 * @param action  What happened.
 * @return State after.
 */
export function buildReducer(
	current: BuildScreen,
	action: BuildAction
): BuildScreen {
	switch ( action.type ) {
		case 'received':
			return { ...current, state: action.state };
		case 'advanced':
			return { ...current, state: action.state, error: '' };
		case 'failed':
			return { ...current, error: action.error };
		case 'errorCleared':
			// Sent on every edit of a field, so nothing renders again when there is no error.
			return current.error ? { ...current, error: '' } : current;
		case 'startRequested':
			return { ...current, error: '', isStarting: true };
		case 'started':
			return { ...current, state: action.state, isStarting: false };
		case 'startFailed':
			return { ...current, error: action.error, isStarting: false };
	}
}
