/**
 * Building the site from the first run and the Overview tab, against mocked REST responses.
 */
import {
	act,
	fireEvent,
	render,
	screen,
	waitFor,
} from '@testing-library/react';
import { speak } from '@wordpress/a11y';
import { describe, expect, it, vi } from 'vitest';
import { api } from '../lib/api';
import { App } from '../app';
import { job, lastBuild, setUpScreen, state } from './test-helpers';

vi.mock( '@wordpress/a11y', () => ( { speak: vi.fn() } ) );
vi.mock( '../lib/api' );
setUpScreen();

describe( 'Building', () => {
	it( 'asks only for the destination on the first run', async () => {
		vi.mocked( api.status ).mockResolvedValue( state() );
		vi.mocked( api.start ).mockResolvedValue( state( { job } ) );
		render( <App /> );

		const input = await screen.findByLabelText(
			'Where will the site live?'
		);
		fireEvent.change( input, { target: { value: 'ftp://example.com' } } );
		fireEvent.click( screen.getByRole( 'button', { name: 'Build site' } ) );
		expect( api.start ).not.toHaveBeenCalled();
		expect(
			screen.getAllByText(
				'Enter an address that starts with https:// or http://.'
			).length
		).toBeGreaterThan( 0 );
		expect( input.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( speak ).toHaveBeenCalledWith(
			'Enter an address that starts with https:// or http://.',
			'assertive'
		);

		fireEvent.change( input, {
			target: { value: 'https://example.com/blog/' },
		} );
		fireEvent.click( screen.getByRole( 'button', { name: 'Build site' } ) );
		expect( api.start ).toHaveBeenCalledWith( 'https://example.com/blog/' );
		expect(
			await screen.findByText( 'Rendering page 2 of 4' )
		).toBeTruthy();
	} );

	it.each( [
		[ 'https://example.com/a b', 'Remove the spaces' ],
		[ 'https:example.com', 'starts with https://' ],
		[ 'https://', 'Enter a complete address' ],
		[ 'https://user:pass@example.com/', 'user name and password' ],
		[ 'https://@example.com/', 'user name and password' ],
		[ 'https://example.com/blog/?a=1', 'Remove the "?"' ],
		[ 'https://example.com/blog/?', 'Remove the "?"' ],
		[ 'https://example.com/blog/#top', 'Remove the "#"' ],
	] )( 'names what is wrong with %s', async ( address, problem ) => {
		vi.mocked( api.status ).mockResolvedValue( state() );
		render( <App /> );

		const input = await screen.findByLabelText(
			'Where will the site live?'
		);
		fireEvent.change( input, { target: { value: address } } );
		fireEvent.click( screen.getByRole( 'button', { name: 'Build site' } ) );

		expect( api.start ).not.toHaveBeenCalled();
		expect( screen.getByRole( 'form' ).textContent ).toContain( problem );
		expect( screen.queryByText( /Links will start with/ ) ).toBeNull();
	} );

	it( 'sends an address the way the server reads it', async () => {
		vi.mocked( api.status ).mockResolvedValue( state() );
		vi.mocked( api.start ).mockResolvedValue( state( { job } ) );
		render( <App /> );

		fireEvent.change(
			await screen.findByLabelText( 'Where will the site live?' ),
			{ target: { value: ' HTTPS://Example.com/a@b/ ' } }
		);
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Build site' } )
			);
		} );

		expect( api.start ).toHaveBeenCalledWith( 'https://Example.com/a@b/' );
	} );

	it( 'advances a running build until it is ready', async () => {
		vi.mocked( api.status ).mockResolvedValue( state( { job } ) );
		vi.mocked( api.advance ).mockResolvedValue(
			state( { job: { ...job, status: 'succeeded' }, lastBuild } )
		);
		render( <App /> );

		expect(
			await screen.findByText( 'Your site is built and checked' )
		).toBeTruthy();
		expect(
			screen
				.getByRole( 'link', { name: 'Download website files' } )
				.getAttribute( 'href' )
		).toBe( lastBuild.downloadUrl );
		expect( screen.getByText( '4 pages, 2.0 MB' ) ).toBeTruthy();
	} );

	it( 'says when the page has to stay open, and cancels', async () => {
		vi.mocked( api.status ).mockResolvedValue(
			state( { job, lastBuild, runsInBackground: false } )
		);
		vi.mocked( api.cancel ).mockResolvedValue(
			state( { job: { ...job, status: 'cancelled' }, lastBuild } )
		);
		render( <App /> );

		expect( await screen.findByText( /Keep this page open/ ) ).toBeTruthy();
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Cancel build' } )
			);
		} );
		expect( screen.getByText( 'The build was cancelled.' ) ).toBeTruthy();
		expect(
			screen.getByRole( 'link', { name: 'Download website files' } )
		).toBeTruthy();
	} );

	it( 'groups what blocks a download and keeps the previous build', async () => {
		vi.mocked( api.status ).mockResolvedValue(
			state( {
				lastBuild,
				job: {
					...job,
					status: 'failed',
					message: 'The site has problems.',
					problems: [
						{
							category: 'must_fix',
							code: 'broken_link',
							target: '/missing/',
							title: 'A link leads to a missing page',
							detail: 'The footer links to /missing/.',
							pages: [ '/', '/about/' ],
							pageCount: 2,
							editUrl: 'https://example.com/edit',
							editLabel: 'Edit footer',
							note: '',
						},
					],
				},
			} )
		);
		render( <App /> );

		expect(
			await screen.findByText( 'Fix 1 problem, then build again' )
		).toBeTruthy();
		expect( screen.getByText( 'Must fix (1)' ) ).toBeTruthy();
		expect(
			screen.getByText(
				'This appears on 2 pages, but you only need to fix it once.'
			)
		).toBeTruthy();
		expect(
			screen.getByRole( 'link', { name: 'Edit footer' } )
		).toBeTruthy();
		expect(
			screen.queryByRole( 'link', { name: 'Download website files' } )
		).toBeNull();
		expect(
			screen.getByRole( 'link', { name: /Download previous build/ } )
		).toBeTruthy();
	} );

	it( 'shows why a build could not start', async () => {
		vi.mocked( api.status ).mockResolvedValue( state() );
		vi.mocked( api.start ).mockRejectedValue( {
			code: 'staticberg_build_running',
			message: 'A build is already running.',
		} );
		render( <App /> );

		fireEvent.change(
			await screen.findByLabelText( 'Where will the site live?' ),
			{ target: { value: 'https://example.com/' } }
		);
		fireEvent.click( screen.getByRole( 'button', { name: 'Build site' } ) );
		await waitFor( () =>
			expect(
				screen.getByText( 'A build is already running.' )
			).toBeTruthy()
		);
	} );

	it( 'lists what changed since the last build and rebuilds for the saved address', async () => {
		vi.mocked( api.status ).mockResolvedValue(
			state( {
				lastBuild: {
					...lastBuild,
					changes: {
						total: 3,
						items: [
							{
								title: 'Winter birds',
								detail: 'Post updated',
								time: 1700000200,
							},
							{
								title: 'Site styles',
								detail: 'Affects every page',
								time: 0,
							},
						],
					},
				},
			} )
		);
		vi.mocked( api.start ).mockResolvedValue( state( { job } ) );
		render( <App /> );

		expect(
			await screen.findByText(
				'Your site has changed since the last build'
			)
		).toBeTruthy();
		expect( screen.getByText( 'Winter birds' ) ).toBeTruthy();
		expect( screen.getByText( 'And 1 more change.' ) ).toBeTruthy();
		expect(
			screen.queryByText( 'Your site is built and checked' )
		).toBeNull();
		fireEvent.click( screen.getByRole( 'button', { name: 'Build site' } ) );
		expect( api.start ).toHaveBeenCalledWith( undefined );
	} );
} );
