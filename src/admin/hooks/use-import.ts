/**
 * Uploads a source, imports it, and follows an import whose request got no answer.
 */
import { useEffect, useReducer } from '@wordpress/element';
import { speak } from '@wordpress/a11y';
import { __, sprintf } from '@wordpress/i18n';
import { api, errorMessage } from '../lib/api';
import { followImport } from '../lib/follow-import';
import { formatSize } from '../lib/format';
import {
	importReducer,
	INITIAL_IMPORT,
	type Consent,
} from '../reducers/import';
import type { ImportUpload } from '../types';

/**
 * Manages an import.
 *
 * @param maxUploadBytes Largest file the server accepts.
 * @param onClose        Leaves the import screen.
 * @return State of the screen, and the actions.
 */
export function useImport( maxUploadBytes: number, onClose: () => void ) {
	const [ screen, dispatch ] = useReducer( importReducer, INITIAL_IMPORT );
	const { upload, busy, consent } = screen;

	// Leaving stops the screen from sending the next step, which would leave the import half done.
	const isImporting = busy === 'theme' || busy === 'content';
	useEffect( () => {
		if ( ! isImporting ) {
			return;
		}
		const warn = ( event: BeforeUnloadEvent ) => event.preventDefault();
		window.addEventListener( 'beforeunload', warn );

		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ isImporting ] );

	/**
	 * Uploads a chosen file to be checked.
	 *
	 * @param file Chosen file, if any.
	 */
	async function choose( file: File | undefined ): Promise< void > {
		if ( ! file ) {
			return;
		}
		dispatch( { type: 'errorCleared' } );
		// The server drops an oversized request without saying why, so check first.
		if ( file.size > maxUploadBytes ) {
			dispatch( {
				type: 'failed',
				error: sprintf(
					/* translators: 1: size of the chosen file, 2: largest size accepted. */
					__(
						'This file is %1$s, and this server accepts up to %2$s. Raise the upload limit or use "wp staticberg import".',
						'staticberg'
					),
					formatSize( file.size ),
					formatSize( maxUploadBytes )
				),
			} );
			return;
		}
		dispatch( { type: 'uploadStarted' } );
		try {
			const next = await api.uploadSource( file );
			dispatch( { type: 'uploaded', upload: next } );
			speak(
				__(
					'The source was checked. Nothing has changed yet.',
					'staticberg'
				)
			);
		} catch ( caught ) {
			dispatch( {
				type: 'failed',
				error: errorMessage(
					caught,
					__( 'The file could not be uploaded.', 'staticberg' )
				),
			} );
		}
	}

	/**
	 * Imports a checked upload.
	 *
	 * @param source Upload to import.
	 */
	async function run( source: ImportUpload ): Promise< void > {
		// Followed here as well as on screen, to know which step a failure belongs to.
		let step: 'theme' | 'content' = 'theme';
		/** Shows and announces a completed import. */
		const finish = () => {
			dispatch( { type: 'imported' } );
			speak( __( 'Your site was imported.', 'staticberg' ) );
		};
		dispatch( { type: 'importStarted' } );
		speak( __( 'Preparing the theme and plugins.', 'staticberg' ) );
		try {
			// Also needed when the theme and plugins are already active: this checks that they are the declared ones.
			await api.installTheme(
				source.id,
				consent.theme,
				consent.plugins,
				consent.removeSample
			);
			step = 'content';
			dispatch( { type: 'progressed', busy: step } );
			speak( __( 'Importing your content.', 'staticberg' ) );
			await api.importSource( source.id, consent.removeSample );
			finish();
		} catch ( caught ) {
			const { code, data } = ( caught ?? {} ) as {
				code?: string;
				data?: { partial?: boolean };
			};
			// A server or proxy can drop a long request while the import carries on, so ask how it went.
			if ( step === 'content' && ! code?.startsWith( 'staticberg_' ) ) {
				dispatch( { type: 'progressed', busy: 'checking' } );
				speak(
					__( 'Checking whether the import finished.', 'staticberg' )
				);
				const outcome = await followImport( source.id );
				if ( outcome.status === 'succeeded' ) {
					finish();
				} else {
					dispatch( {
						type: 'importFailed',
						error: outcome.message,
						isBroken: outcome.partial,
					} );
				}
				return;
			}
			dispatch( {
				type: 'importFailed',
				isBroken: !! data?.partial,
				isUploadLost: code === 'staticberg_no_upload',
				error: errorMessage(
					caught,
					step === 'content'
						? __(
								'The import did not finish, and the site may hold part of the source. Reset the site before trying again.',
								'staticberg'
							)
						: __(
								'Preparing the theme and plugins did not finish. Reload the page and try again.',
								'staticberg'
							)
				),
			} );
		}
	}

	/** Discards any upload and leaves the screen. */
	async function cancel(): Promise< void > {
		if ( upload ) {
			try {
				await api.discardUpload();
			} catch ( caught ) {
				dispatch( {
					type: 'failed',
					error: errorMessage(
						caught,
						__(
							'The uploaded file could not be deleted.',
							'staticberg'
						)
					),
				} );
				return;
			}
		}
		onClose();
	}

	return {
		...screen,
		choose,
		run,
		cancel,
		/**
		 * Takes a changed confirmation.
		 *
		 * @param change Answers that changed.
		 */
		changeConsent( change: Partial< Consent > ): void {
			dispatch( { type: 'consented', change } );
		},
	};
}
