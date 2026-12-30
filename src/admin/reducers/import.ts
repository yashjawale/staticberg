/**
 * State of the import screen, from choosing a file to the finished import.
 */
import type { ImportUpload } from '../types';

export type Busy = '' | 'uploading' | 'theme' | 'content' | 'checking';

// What the person agreed to for the upload on screen.
export type Consent = {
	removeSample: boolean;
	theme: boolean;
	plugins: boolean;
};

export type ImportScreen = {
	upload: ImportUpload | null;
	busy: Busy;
	error: string;
	// The import stopped partway: nothing further can work until the site is reset.
	isBroken: boolean;
	isDone: boolean;
	consent: Consent;
};

export type ImportAction =
	| { type: 'errorCleared' }
	| { type: 'failed'; error: string }
	| { type: 'uploadStarted' }
	| { type: 'uploaded'; upload: ImportUpload }
	| { type: 'consented'; change: Partial< Consent > }
	| { type: 'importStarted' }
	| { type: 'progressed'; busy: 'content' | 'checking' }
	| { type: 'imported' }
	| {
			type: 'importFailed';
			error: string;
			isBroken: boolean;
			// The server no longer has the file, so it has to be chosen again.
			isUploadLost?: boolean;
	  };

const NO_CONSENT: Consent = {
	removeSample: false,
	theme: false,
	plugins: false,
};

export const INITIAL_IMPORT: ImportScreen = {
	upload: null,
	busy: '',
	error: '',
	isBroken: false,
	isDone: false,
	consent: NO_CONSENT,
};

/**
 * Applies what happened to the import screen.
 *
 * @param current State before.
 * @param action  What happened.
 * @return State after.
 */
export function importReducer(
	current: ImportScreen,
	action: ImportAction
): ImportScreen {
	switch ( action.type ) {
		case 'errorCleared':
			return { ...current, error: '' };
		case 'failed':
			return { ...current, error: action.error, busy: '' };
		case 'uploadStarted':
			return { ...current, error: '', busy: 'uploading' };
		case 'uploaded':
			// Consent was given for the file before, not for this one.
			return {
				...current,
				upload: action.upload,
				consent: NO_CONSENT,
				busy: '',
			};
		case 'consented':
			return {
				...current,
				consent: { ...current.consent, ...action.change },
			};
		case 'importStarted':
			return { ...current, error: '', busy: 'theme' };
		case 'progressed':
			return { ...current, busy: action.busy };
		case 'imported':
			return { ...current, isDone: true, busy: '' };
		case 'importFailed':
			return {
				...current,
				upload: action.isUploadLost ? null : current.upload,
				error: action.error,
				isBroken: action.isBroken,
				busy: '',
			};
	}
}
