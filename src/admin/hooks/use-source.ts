/**
 * Loads what a source would record, and creates the download.
 */
import { useEffect, useReducer } from '@wordpress/element';
import { speak } from '@wordpress/a11y';
import { __ } from '@wordpress/i18n';
import { api, errorMessage } from '../lib/api';
import {
	INITIAL_SOURCE,
	sourceReducer,
	type ThemeDraft,
} from '../reducers/source';

/**
 * Manages the Source tab.
 *
 * @return State of the tab, and the actions.
 */
export function useSource() {
	const [ screen, dispatch ] = useReducer( sourceReducer, INITIAL_SOURCE );
	const { source, theme, isChanging } = screen;
	const isAsking = !! source && ( source.theme.needed || isChanging );

	useEffect( () => {
		api.source()
			.then( ( next ) => dispatch( { type: 'loaded', source: next } ) )
			.catch( () =>
				dispatch( {
					type: 'loadFailed',
					error: __(
						'The source settings could not be loaded. Reload the page.',
						'staticberg'
					),
				} )
			);
	}, [] );

	/** Creates the source download. */
	async function create(): Promise< void > {
		dispatch( { type: 'exportStarted' } );
		try {
			const next = await api.createSource(
				isAsking && theme.source
					? { ...theme, source: theme.source }
					: undefined
			);
			dispatch( { type: 'exported', source: next } );
			speak(
				__( 'The site source is ready to download.', 'staticberg' )
			);
		} catch ( caught ) {
			dispatch( {
				type: 'exportFailed',
				error: errorMessage(
					caught,
					__(
						'The source could not be created. A large site may take longer than the server allows; use "wp staticberg export" instead.',
						'staticberg'
					)
				),
			} );
		}
	}

	return {
		...screen,
		isAsking,
		create,
		// A failed reload keeps what is on screen.
		/** Asks again what a source would record. */
		reload(): void {
			api.source().then(
				( next ) => dispatch( { type: 'loaded', source: next } ),
				() => {}
			);
		},
		/**
		 * Takes a changed answer about the theme.
		 *
		 * @param answer New answer.
		 */
		answerTheme( answer: ThemeDraft ): void {
			dispatch( { type: 'themeAnswered', theme: answer } );
		},
		/** Asks about the theme again. */
		changeTheme(): void {
			dispatch( { type: 'changeStarted' } );
		},
		/** Goes back to the recorded answer. */
		keepTheme(): void {
			dispatch( { type: 'changeCancelled' } );
		},
	};
}
