/**
 * Loads the build state and keeps a running build moving while the screen is open.
 */
import { useCallback, useEffect, useReducer, useRef } from '@wordpress/element';
import { speak } from '@wordpress/a11y';
import { __ } from '@wordpress/i18n';
import { api, errorMessage } from '../lib/api';
import { buildReducer, INITIAL_BUILD } from '../reducers/build';
import type { BuildState, Job } from '../types';

const wait = ( milliseconds: number ) =>
	new Promise( ( resolve ) => window.setTimeout( resolve, milliseconds ) );

/**
 * Words a change of the build for screen readers.
 *
 * @param job Build after the change.
 * @return Announcement, or an empty string when nothing is worth saying.
 */
function announcement( job: Job ): string {
	if ( job.status === 'succeeded' ) {
		return __( 'The site is built and ready to download.', 'staticberg' );
	}
	if ( job.status === 'failed' ) {
		return job.message;
	}
	if ( job.status === 'cancelled' ) {
		return __( 'The build was cancelled.', 'staticberg' );
	}

	// Stages rather than pages, so a long build does not talk without pause.
	return {
		discover: __( 'Finding published pages.', 'staticberg' ),
		render: __( 'Rendering pages.', 'staticberg' ),
		validate: __( 'Checking links and files.', 'staticberg' ),
		package: __( 'Creating the ZIP.', 'staticberg' ),
	}[ job.stage ];
}

/**
 * Manages the build.
 *
 * @return State, the last error, and the actions.
 */
export function useBuild() {
	const [ { state, error, isStarting }, dispatch ] = useReducer(
		buildReducer,
		INITIAL_BUILD
	);
	// React state updates after a handler returns; the ref blocks a rapid second start.
	const isStartingRef = useRef( false );
	const announced = useRef( '' );
	const runningId = state?.job?.status === 'running' ? state.job.id : '';

	// A failed refresh keeps what is on screen.
	const refresh = useCallback( () => {
		api.status().then(
			( next ) => dispatch( { type: 'received', state: next } ),
			() => {}
		);
	}, [] );

	useEffect( () => {
		api.status()
			.then( ( next ) => dispatch( { type: 'received', state: next } ) )
			.catch( () =>
				dispatch( {
					type: 'failed',
					error: __(
						'The build status could not be loaded. Reload the page.',
						'staticberg'
					),
				} )
			);
	}, [] );

	// Each progress request also runs a step, which is how a site without WP-Cron finishes a build.
	useEffect( () => {
		if ( ! runningId ) {
			return;
		}
		let isOpen = true;
		( async () => {
			while ( isOpen ) {
				try {
					const next = await api.advance();
					if ( ! isOpen ) {
						break;
					}
					dispatch( { type: 'advanced', state: next } );
					if ( next.job?.status !== 'running' ) {
						break;
					}
					// While WP-Cron holds the build there is nothing to do; ask less often.
					await wait( next.worked ? 100 : 2000 );
				} catch {
					if ( ! isOpen ) {
						break;
					}
					dispatch( {
						type: 'failed',
						error: __(
							'The server did not answer. The build is saved and is tried again in a few seconds.',
							'staticberg'
						),
					} );
					await wait( 5000 );
				}
			}
		} )();

		return () => {
			isOpen = false;
		};
	}, [ runningId ] );

	const message = state?.job ? announcement( state.job ) : '';
	useEffect( () => {
		// The state on load is on screen already; announce what changes after it.
		if ( message && announced.current && message !== announced.current ) {
			speak( message );
		}
		announced.current = message || ( state ? ' ' : '' );
	}, [ message, state ] );

	// The user may have edited the site in another tab; ask again what changed when they come back.
	useEffect( () => {
		if ( runningId ) {
			return;
		}
		const refreshVisible = () => {
			if ( document.visibilityState === 'visible' ) {
				refresh();
			}
		};
		document.addEventListener( 'visibilitychange', refreshVisible );

		return () =>
			document.removeEventListener( 'visibilitychange', refreshVisible );
	}, [ runningId, refresh ] );

	async function saveSettings(
		settings: Partial< BuildState[ 'settings' ] >
	): Promise< boolean > {
		dispatch( { type: 'errorCleared' } );
		try {
			const next = await api.saveSettings( settings );
			dispatch( { type: 'received', state: next } );
			speak( __( 'Settings saved.', 'staticberg' ) );
			return true;
		} catch ( caught ) {
			dispatch( {
				type: 'failed',
				error: errorMessage(
					caught,
					__( 'The settings could not be saved.', 'staticberg' )
				),
			} );
			return false;
		}
	}

	async function start( destinationUrl?: string ): Promise< void > {
		if ( isStartingRef.current ) {
			return;
		}
		isStartingRef.current = true;
		dispatch( { type: 'startRequested' } );
		try {
			const next = await api.start( destinationUrl );
			dispatch( { type: 'started', state: next } );
		} catch ( caught ) {
			dispatch( {
				type: 'startFailed',
				error: errorMessage(
					caught,
					__(
						'The build could not be started. Reload the page and try again.',
						'staticberg'
					)
				),
			} );
		} finally {
			isStartingRef.current = false;
		}
	}

	async function cancel(): Promise< void > {
		try {
			const next = await api.cancel();
			dispatch( { type: 'received', state: next } );
		} catch {
			dispatch( {
				type: 'failed',
				error: __( 'The build could not be cancelled.', 'staticberg' ),
			} );
		}
	}

	const clearError = useCallback(
		() => dispatch( { type: 'errorCleared' } ),
		[]
	);

	return {
		state,
		error,
		clearError,
		isStarting,
		start,
		cancel,
		saveSettings,
	};
}
