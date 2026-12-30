/**
 * State of the Source tab: what the server says, the theme question, and an export in flight.
 */
import type { SourceState, ThemeRequest } from '../types';

// An answer to where the theme comes from, before one is chosen.
export type ThemeDraft = Omit< ThemeRequest, 'source' > & {
	source?: ThemeRequest[ 'source' ];
};

export type SourceScreen = {
	// Null until the server first answers.
	source: SourceState | null;
	error: string;
	isExporting: boolean;
	// Nothing is preselected: a wrong guess only shows when a rebuild installs other code.
	theme: ThemeDraft;
	// Whether the recorded answer about the theme is being replaced.
	isChanging: boolean;
};

export type SourceAction =
	| { type: 'loaded'; source: SourceState }
	| { type: 'loadFailed'; error: string }
	| { type: 'themeAnswered'; theme: ThemeDraft }
	| { type: 'changeStarted' }
	| { type: 'changeCancelled' }
	| { type: 'exportStarted' }
	| { type: 'exported'; source: SourceState }
	| { type: 'exportFailed'; error: string };

export const INITIAL_SOURCE: SourceScreen = {
	source: null,
	error: '',
	isExporting: false,
	theme: {},
	isChanging: false,
};

/**
 * Applies what happened to the Source tab.
 *
 * @param current State before.
 * @param action  What happened.
 * @return State after.
 */
export function sourceReducer(
	current: SourceScreen,
	action: SourceAction
): SourceScreen {
	switch ( action.type ) {
		case 'loaded':
			return { ...current, source: action.source };
		case 'loadFailed':
			return { ...current, error: action.error };
		case 'themeAnswered':
			return { ...current, theme: action.theme };
		case 'changeStarted':
			// Starts from the recorded answer, so only what differs has to be retyped.
			return {
				...current,
				theme: current.source?.theme.recorded ?? {},
				isChanging: true,
			};
		case 'changeCancelled':
			return { ...current, isChanging: false };
		case 'exportStarted':
			return { ...current, error: '', isExporting: true };
		case 'exported':
			return {
				...current,
				source: action.source,
				isChanging: false,
				isExporting: false,
			};
		case 'exportFailed':
			return { ...current, error: action.error, isExporting: false };
	}
}
