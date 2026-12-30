/**
 * Which part of the admin screen is shown.
 */
export type Navigation = {
	tab: string;
	// Set when the person asked for the GitHub Pages guide.
	isGuideOpen: boolean;
	// The import screen replaces the tabs.
	isImporting: boolean;
};

export type NavigationAction =
	| { type: 'tabOpened'; tab: string }
	| { type: 'guideRequested' }
	| { type: 'importOpened' }
	| { type: 'importClosed' };

export const INITIAL_NAVIGATION: Navigation = {
	tab: 'overview',
	isGuideOpen: false,
	isImporting: false,
};

/**
 * Applies a move around the screen.
 *
 * @param current State before.
 * @param action  Where to go.
 * @return State after.
 */
export function navigationReducer(
	current: Navigation,
	action: NavigationAction
): Navigation {
	switch ( action.type ) {
		case 'tabOpened':
			// Opening a tab by hand leaves the guide closed.
			return { ...current, tab: action.tab, isGuideOpen: false };
		case 'guideRequested':
			return { ...current, tab: 'source', isGuideOpen: true };
		case 'importOpened':
			return { ...current, isImporting: true };
		case 'importClosed':
			return { ...current, isImporting: false };
	}
}
