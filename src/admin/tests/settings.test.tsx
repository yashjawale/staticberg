/**
 * The address and search settings, against mocked REST responses.
 */
import { act, fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { api } from '../lib/api';
import { App } from '../app';
import { lastBuild, settings, setUpScreen, state } from './test-helpers';

vi.mock( '@wordpress/a11y', () => ( { speak: vi.fn() } ) );
vi.mock( '../lib/api' );
setUpScreen();

describe( 'Settings', () => {
	it( 'drops a refusal from the server on editing or leaving the tab', async () => {
		vi.mocked( api.status ).mockResolvedValue( state( { lastBuild } ) );
		vi.mocked( api.saveSettings ).mockRejectedValue( {
			code: 'staticberg_invalid_destination_url',
			message: 'The server refused it.',
		} );
		render( <App /> );
		fireEvent.click(
			await screen.findByRole( 'tab', { name: 'Settings' } )
		);
		const save = async () =>
			act( async () => {
				fireEvent.click(
					screen.getByRole( 'button', { name: 'Save' } )
				);
			} );

		await save();
		expect( screen.getByText( 'The server refused it.' ) ).toBeTruthy();
		fireEvent.change(
			screen.getByLabelText( 'Where will the site live?' ),
			{ target: { value: 'https://example.org/' } }
		);
		expect( screen.queryByText( 'The server refused it.' ) ).toBeNull();

		await save();
		expect( screen.getByText( 'The server refused it.' ) ).toBeTruthy();
		fireEvent.click( screen.getByRole( 'tab', { name: 'Overview' } ) );
		expect( screen.queryByText( 'The server refused it.' ) ).toBeNull();
	} );

	it( 'saves the address from the settings tab and explains its path', async () => {
		vi.mocked( api.status ).mockResolvedValue( state( { lastBuild } ) );
		vi.mocked( api.saveSettings ).mockResolvedValue(
			state( { lastBuild } )
		);
		render( <App /> );

		fireEvent.click(
			await screen.findByRole( 'tab', { name: 'Settings' } )
		);
		const input = await screen.findByLabelText(
			'Where will the site live?'
		);
		expect(
			screen.getByText( 'Links will start with /blog/.' )
		).toBeTruthy();
		fireEvent.change( input, { target: { value: 'https://example.org' } } );
		expect(
			screen.getByText( 'The site will sit at the top of its domain.' )
		).toBeTruthy();
		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Save' } ) );
		} );
		expect( api.saveSettings ).toHaveBeenCalledWith( {
			destinationUrl: 'https://example.org',
		} );
		expect( screen.getByText( 'Settings saved.' ) ).toBeTruthy();
	} );

	it( 'offers search before the first build, keeping the typed address', async () => {
		vi.mocked( api.status ).mockResolvedValue( state() );
		vi.mocked( api.saveSettings ).mockResolvedValue(
			state( { settings: settings( '', { search: true } ) } )
		);
		render( <App /> );

		const input = await screen.findByLabelText(
			'Where will the site live?'
		);
		fireEvent.change( input, {
			target: { value: 'https://example.com/blog/' },
		} );
		const toggle = screen.getByRole( 'checkbox', {
			name: 'Search on the static site',
		} );
		await act( async () => {
			fireEvent.click( toggle );
		} );

		expect( api.saveSettings ).toHaveBeenCalledWith( { search: true } );
		expect( api.start ).not.toHaveBeenCalled();
		expect( toggle ).toHaveProperty( 'checked', true );
		expect( input ).toHaveProperty( 'value', 'https://example.com/blog/' );
	} );

	it( 'turns search on and says when this server cannot index', async () => {
		const unavailable = { searchAvailable: false };
		vi.mocked( api.status ).mockResolvedValue(
			state( { lastBuild, settings: settings( '', unavailable ) } )
		);
		vi.mocked( api.saveSettings ).mockResolvedValue(
			state( {
				lastBuild,
				settings: settings( '', { ...unavailable, search: true } ),
			} )
		);
		render( <App /> );

		fireEvent.click(
			await screen.findByRole( 'tab', { name: 'Settings' } )
		);
		const toggle = await screen.findByRole( 'checkbox', {
			name: 'Search on the static site',
		} );
		expect( toggle ).toHaveProperty( 'checked', false );
		await act( async () => {
			fireEvent.click( toggle );
		} );

		expect( api.saveSettings ).toHaveBeenCalledWith( { search: true } );
		expect( toggle ).toHaveProperty( 'checked', true );
		expect(
			screen.getAllByText( /Pagefind was not found on this server/ )
		).not.toHaveLength( 0 );
	} );
} );
