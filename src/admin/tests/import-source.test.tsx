/**
 * Starting a site from existing source, against mocked REST responses.
 */
import { act, fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { api } from '../lib/api';
import { App } from '../app';
import { IMPORT_CHECK_MS } from '../lib/follow-import';
import {
	importState,
	lastBuild,
	setUpScreen,
	sourceState,
	state,
	upload,
} from './test-helpers';
import type { ImportRun } from '../types';

vi.mock( '@wordpress/a11y', () => ( { speak: vi.fn() } ) );
vi.mock( '../lib/api' );
setUpScreen();

/**
 * Opens the import screen from the first run and chooses a file.
 *
 * @param size Size of the chosen file in bytes.
 */
async function chooseSource( size = 1000 ): Promise< void > {
	vi.mocked( api.status ).mockResolvedValue( state() );
	vi.mocked( api.importState ).mockResolvedValue(
		importState( { available: true, reason: '', sampleContent: true } )
	);
	const view = render( <App /> );
	fireEvent.click(
		await screen.findByRole( 'button', {
			name: 'Start from existing source',
		} )
	);
	const file = new File( [ 'zip' ], 'source.zip' );
	Object.defineProperty( file, 'size', { value: size } );
	fireEvent.change(
		view.container.querySelector( 'input[type="file"]' ) as Element,
		{ target: { files: [ file ] } }
	);
}

describe( 'Import', () => {
	it( 'names the saved address an import would replace', async () => {
		vi.mocked( api.uploadSource ).mockResolvedValue( {
			...upload,
			replaces: 'https://mine.example/',
		} );
		await chooseSource();

		expect(
			await screen.findByText(
				'https://old.example/site/ (replaces the saved address https://mine.example/)'
			)
		).toBeTruthy();
	} );

	it( 'imports only after both changes are confirmed', async () => {
		vi.mocked( api.uploadSource ).mockResolvedValue( upload );
		vi.mocked( api.installTheme ).mockResolvedValue( {} );
		vi.mocked( api.importSource ).mockResolvedValue( {} );
		await chooseSource();

		const button = await screen.findByRole( 'button', { name: 'Import' } );
		expect( screen.getByText( 'Old site' ) ).toBeTruthy();
		// The address the source records is shown before anything changes.
		expect( screen.getByText( 'https://old.example/site/' ) ).toBeTruthy();
		expect( screen.getByText( '2 posts, 1 page' ) ).toBeTruthy();
		const boxes = screen.getAllByRole( 'checkbox' );
		expect( boxes ).toHaveLength( 2 );
		fireEvent.click( boxes[ 0 ] );
		expect( button.getAttribute( 'aria-disabled' ) ).toBe( 'true' );
		fireEvent.click( button );
		expect( api.installTheme ).not.toHaveBeenCalled();

		fireEvent.click(
			screen.getByRole( 'checkbox', {
				name: 'Install and activate the theme "mytheme" from https://example.com/mytheme.zip',
			} )
		);
		fireEvent.click( button );

		expect(
			await screen.findByRole( 'heading', {
				name: 'Your site was imported',
			} )
		).toBeTruthy();
		expect( api.installTheme ).toHaveBeenCalledWith(
			'abc',
			true,
			false,
			true
		);
		expect( api.importSource ).toHaveBeenCalledWith( 'abc', true );
	} );

	it( 'stops offering an import that failed partway', async () => {
		vi.mocked( api.uploadSource ).mockResolvedValue( {
			...upload,
			theme: { ...upload.theme, change: 'none' },
			sampleContent: false,
		} );
		vi.mocked( api.installTheme ).mockResolvedValue( {} );
		vi.mocked( api.importSource ).mockRejectedValue( {
			code: 'staticberg_import_failed',
			message: 'WordPress rejected a page. Reset the site.',
			data: { partial: true },
		} );
		await chooseSource();

		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Import' } )
		);

		expect(
			(
				await screen.findAllByText(
					'WordPress rejected a page. Reset the site.'
				)
			).length
		).toBeGreaterThan( 0 );
		expect( screen.queryByRole( 'button', { name: 'Import' } ) ).toBeNull();
		expect( screen.getByRole( 'button', { name: 'Close' } ) ).toBeTruthy();
	} );

	/**
	 * Starts an import whose request is dropped, then waits for one check of how it went.
	 *
	 * @param run What the server says about it.
	 */
	async function importWithDroppedRequest( run: ImportRun ): Promise< void > {
		vi.mocked( api.uploadSource ).mockResolvedValue( {
			...upload,
			theme: { ...upload.theme, change: 'none' },
			sampleContent: false,
		} );
		vi.mocked( api.installTheme ).mockResolvedValue( {} );
		vi.mocked( api.importSource ).mockRejectedValue( {
			code: 'invalid_json',
		} );
		await chooseSource();
		const button = await screen.findByRole( 'button', { name: 'Import' } );
		vi.mocked( api.importState ).mockResolvedValue(
			importState( { import: run } )
		);

		vi.useFakeTimers();
		fireEvent.click( button );
		await act( () => vi.advanceTimersByTimeAsync( IMPORT_CHECK_MS ) );
	}

	it( 'reports a completed import whose request was dropped', async () => {
		await importWithDroppedRequest( {
			id: 'abc',
			status: 'succeeded',
			partial: false,
			message: '',
		} );

		expect(
			screen.getByRole( 'heading', { name: 'Your site was imported' } )
		).toBeTruthy();
	} );

	it( 'asks for a reset when a dropped import stopped partway', async () => {
		await importWithDroppedRequest( {
			id: 'abc',
			status: 'interrupted',
			partial: true,
			message: '',
		} );

		expect(
			screen.getAllByText( /stopped partway. Reset the site/ ).length
		).toBeGreaterThan( 0 );
		expect( screen.queryByRole( 'button', { name: 'Import' } ) ).toBeNull();
	} );

	it( 'says on the first screen that an import stopped partway', async () => {
		vi.mocked( api.status ).mockResolvedValue( state() );
		vi.mocked( api.importState ).mockResolvedValue(
			importState( {
				reason: 'An import stopped partway.',
				import: {
					id: 'abc',
					status: 'failed',
					partial: true,
					message: '',
				},
			} )
		);
		render( <App /> );

		expect(
			( await screen.findAllByText( 'An import stopped partway.' ) )
				.length
		).toBeGreaterThan( 0 );
		expect(
			screen.queryByRole( 'button', {
				name: 'Start from existing source',
			} )
		).toBeNull();
	} );

	it( 'refuses a file larger than the server takes without sending it', async () => {
		await chooseSource( 9 * 1024 * 1024 );

		expect(
			(
				await screen.findAllByText(
					/This file is 9.0 MB, and this server accepts up to 8.0 MB/
				)
			).length
		).toBeGreaterThan( 0 );
		expect( api.uploadSource ).not.toHaveBeenCalled();
	} );

	it( 'asks for consent before installing the plugins of an upload', async () => {
		vi.mocked( api.uploadSource ).mockResolvedValue( {
			...upload,
			theme: { ...upload.theme, change: 'none' },
			plugins: [
				{
					slug: 'fancy-blocks',
					origin: 'https://downloads.wordpress.org/plugin/fancy-blocks.1.0.zip',
					change: 'install',
				},
			],
			sampleContent: false,
		} );
		vi.mocked( api.installTheme ).mockResolvedValue( {} );
		vi.mocked( api.importSource ).mockResolvedValue( {} );
		await chooseSource();

		const button = await screen.findByRole( 'button', { name: 'Import' } );
		expect( button.getAttribute( 'aria-disabled' ) ).toBe( 'true' );
		expect(
			screen.getByText(
				'https://downloads.wordpress.org/plugin/fancy-blocks.1.0.zip'
			)
		).toBeTruthy();
		fireEvent.click(
			screen.getByLabelText( 'Install and activate 1 plugin' )
		);
		await act( async () => {
			fireEvent.click( button );
		} );
		expect( api.installTheme ).toHaveBeenCalledWith(
			'abc',
			false,
			true,
			false
		);
	} );

	it( 'discards the upload when cancelled', async () => {
		vi.mocked( api.uploadSource ).mockResolvedValue( upload );
		vi.mocked( api.discardUpload ).mockResolvedValue( {} );
		await chooseSource();
		await screen.findByRole( 'button', { name: 'Import' } );

		fireEvent.click( screen.getByRole( 'button', { name: 'Cancel' } ) );

		expect(
			await screen.findByRole( 'button', { name: 'Build site' } )
		).toBeTruthy();
		expect( api.discardUpload ).toHaveBeenCalled();
	} );

	it( 'does not offer import on a site with content, and says why', async () => {
		vi.mocked( api.status ).mockResolvedValue( state( { lastBuild } ) );
		render( <App /> );

		vi.mocked( api.source ).mockResolvedValue( sourceState() );
		fireEvent.click( await screen.findByRole( 'tab', { name: 'Source' } ) );

		expect(
			await screen.findByText( 'This site already has content.' )
		).toBeTruthy();
		expect(
			screen.queryByRole( 'button', {
				name: 'Start from existing source',
			} )
		).toBeNull();
	} );
} );
