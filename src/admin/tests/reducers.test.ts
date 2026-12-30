/**
 * State changes that are awkward to reach through the screen.
 */
import { describe, expect, it } from 'vitest';
import { buildReducer, INITIAL_BUILD } from '../reducers/build';
import { importReducer, INITIAL_IMPORT } from '../reducers/import';
import {
	INITIAL_PLUGIN_INSTALL,
	pluginInstallReducer,
} from '../reducers/plugin-install';
import { upload } from './test-helpers';

describe( 'Reducers', () => {
	it( 'keeps the same build screen when there is no error to clear', () => {
		expect( buildReducer( INITIAL_BUILD, { type: 'errorCleared' } ) ).toBe(
			INITIAL_BUILD
		);
	} );

	it( 'asks for consent again for another upload', () => {
		const agreed = importReducer( INITIAL_IMPORT, {
			type: 'consented',
			change: { theme: true },
		} );

		expect(
			importReducer( agreed, { type: 'uploaded', upload } ).consent
		).toEqual( INITIAL_IMPORT.consent );
	} );

	it( 'goes back to choosing a file when the server lost the upload', () => {
		const running = importReducer(
			{ ...INITIAL_IMPORT, upload },
			{ type: 'importStarted' }
		);
		const failed = importReducer( running, {
			type: 'importFailed',
			error: 'Gone.',
			isBroken: false,
			isUploadLost: true,
		} );

		expect( failed ).toMatchObject( {
			upload: null,
			busy: '',
			error: 'Gone.',
		} );
	} );

	it( 'keeps the answers of a closed plugin form, without its error', () => {
		const filled = pluginInstallReducer( INITIAL_PLUGIN_INSTALL, {
			type: 'fieldsChanged',
			change: { release: 'v1.0.0' },
		} );
		const failed = pluginInstallReducer( filled, {
			type: 'installFailed',
			error: 'No such release.',
		} );
		const closed = pluginInstallReducer( failed, { type: 'closed' } );

		expect( closed.fields.release ).toBe( 'v1.0.0' );
		expect( closed.error ).toBe( '' );
	} );
} );
