/**
 * Moves between the tabs and screens of the admin app.
 */
import { useReducer } from '@wordpress/element';
import { INITIAL_NAVIGATION, navigationReducer } from '../reducers/navigation';

/**
 * Manages what is shown.
 *
 * @param onLeave Called when the person leaves a tab.
 * @return Where the person is, and the moves.
 */
export function useNavigation( onLeave: () => void ) {
	const [ navigation, dispatch ] = useReducer(
		navigationReducer,
		INITIAL_NAVIGATION
	);

	return {
		...navigation,
		/**
		 * Shows a tab.
		 *
		 * @param tab Tab to show.
		 */
		openTab( tab: string ): void {
			onLeave();
			dispatch( { type: 'tabOpened', tab } );
		},
		/** Shows the Source tab with the GitHub Pages guide open. */
		openGuide(): void {
			onLeave();
			dispatch( { type: 'guideRequested' } );
		},
		/** Replaces the tabs with the import screen. */
		openImport(): void {
			dispatch( { type: 'importOpened' } );
		},
		/** Returns from the import screen. */
		closeImport(): void {
			dispatch( { type: 'importClosed' } );
		},
	};
}
