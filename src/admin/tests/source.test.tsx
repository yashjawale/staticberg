/**
 * The Source tab, against mocked REST responses.
 */
import { act, fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { api } from '../lib/api';
import { App } from '../app';
import {
	lastBuild,
	setUpScreen,
	sourceState,
	state,
	upload,
} from './test-helpers';

vi.mock( '@wordpress/a11y', () => ( { speak: vi.fn() } ) );
vi.mock( '../lib/api' );
setUpScreen();

describe( 'Source', () => {
	it( 'asks where the theme comes from, then offers the source and the guide', async () => {
		const source = sourceState( {
			theme: {
				name: 'Field Theme',
				needed: true,
				message: '',
				recorded: null,
			},
		} );
		vi.mocked( api.status ).mockResolvedValue( state( { lastBuild } ) );
		vi.mocked( api.source ).mockResolvedValue( source );
		vi.mocked( api.createSource ).mockResolvedValue( {
			...source,
			theme: { ...source.theme, needed: false },
			download: {
				createdAt: 1700000000,
				url: 'https://example.com/source',
			},
			summary: {
				posts: 2,
				pages: 1,
				items: 3,
				categories: 1,
				tags: 0,
				terms: 2,
				media: 0,
				templates: 0,
				parts: 0,
				patterns: 0,
				menus: 0,
				fonts: 0,
				warnings: [ 'One plugin is not part of source.' ],
			},
		} );
		render( <App /> );

		fireEvent.click( await screen.findByRole( 'tab', { name: 'Source' } ) );
		expect(
			await screen.findByText(
				'Where does the theme "Field Theme" come from?'
			)
		).toBeTruthy();
		expect( screen.getByText( 'https://example.com/blog/' ) ).toBeTruthy();
		// Nothing is assumed about the theme until an origin is chosen.
		expect(
			screen
				.getAllByRole( 'radio' )
				.filter( ( radio ) => ( radio as HTMLInputElement ).checked )
		).toHaveLength( 0 );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Create source download' } )
		);
		expect( api.createSource ).not.toHaveBeenCalled();
		fireEvent.click( screen.getByLabelText( 'A GitHub release' ) );
		fireEvent.change( screen.getByLabelText( 'Repository URL' ), {
			target: { value: 'https://github.com/owner/name' },
		} );
		fireEvent.change( screen.getByLabelText( 'Release' ), {
			target: { value: 'v1.2.0' },
		} );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Create source download' } )
			);
		} );
		expect( api.createSource ).toHaveBeenCalledWith( {
			source: 'github',
			repository: 'https://github.com/owner/name',
			release: 'v1.2.0',
		} );
		expect(
			screen.getByText(
				'2 posts, 1 page, 3 custom post type items, 1 category or tag, 2 custom taxonomy terms'
			)
		).toBeTruthy();
		expect(
			screen.getByText( 'One plugin is not part of source.' )
		).toBeTruthy();
		expect(
			screen
				.getByRole( 'link', { name: /Download site source/ } )
				.getAttribute( 'href' )
		).toBe( 'https://example.com/source' );
		expect( screen.queryByLabelText( 'Repository URL' ) ).toBeNull();
	} );

	it( 'shows what the last export recorded and reported, and lets the theme be changed', async () => {
		const source = sourceState( {
			theme: {
				name: 'Field Theme',
				needed: false,
				message: '',
				recorded: { source: 'wordpress.org' },
			},
			download: {
				createdAt: 1700000000,
				url: 'https://example.com/source',
			},
			summary: {
				...upload.counts,
				warnings: [ 'One plugin is not part of source.' ],
			},
		} );
		vi.mocked( api.status ).mockResolvedValue( state( { lastBuild } ) );
		vi.mocked( api.source ).mockResolvedValue( source );
		vi.mocked( api.createSource ).mockResolvedValue( {
			...source,
			theme: { ...source.theme, recorded: { source: 'local' } },
		} );
		render( <App /> );

		fireEvent.click( await screen.findByRole( 'tab', { name: 'Source' } ) );
		expect(
			await screen.findByText( 'One plugin is not part of source.' )
		).toBeTruthy();
		expect(
			screen.getByText( /coming from the WordPress\.org theme directory/ )
		).toBeTruthy();
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Change where the theme comes from',
			} )
		);
		fireEvent.click(
			screen.getByLabelText( 'Neither: include its files in the source' )
		);
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Create source download' } )
			);
		} );
		expect( api.createSource ).toHaveBeenCalledWith( { source: 'local' } );
		expect(
			screen.getByText(
				'The source includes the files of the theme "Field Theme".'
			)
		).toBeTruthy();
	} );

	it( 'says for a moment that the workflow was copied', async () => {
		// jsdom has no copy command.
		document.execCommand = vi.fn( () => true );
		vi.mocked( api.status ).mockResolvedValue( state( { lastBuild } ) );
		vi.mocked( api.source ).mockResolvedValue( sourceState() );
		render( <App /> );
		fireEvent.click( await screen.findByRole( 'tab', { name: 'Source' } ) );
		const guide = await screen.findByRole( 'button', {
			name: 'Set up GitHub Pages',
		} );
		expect( guide.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
		fireEvent.click( guide );
		expect( guide.getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		// The address travels in the source, so the guide asks for no repository setting.
		expect( screen.getByText( 'https://example.com/blog/' ) ).toBeTruthy();
		expect(
			screen.queryByText( /STATICBERG_DESTINATION|variable/ )
		).toBeNull();
		const copy = await screen.findByRole( 'button', {
			name: 'Copy workflow',
		} );
		expect( screen.queryByText( 'Workflow copied.' ) ).toBeNull();

		vi.useFakeTimers();
		await act( async () => {
			fireEvent.click( copy );
		} );
		expect( document.execCommand ).toHaveBeenCalledWith( 'copy' );
		expect( screen.getByText( 'Workflow copied.' ) ).toBeTruthy();
		// Copying again keeps the confirmation for its full time.
		act( () => {
			vi.advanceTimersByTime( 3000 );
		} );
		await act( async () => {
			fireEvent.click( copy );
		} );
		act( () => {
			vi.advanceTimersByTime( 3000 );
		} );
		expect( screen.getByText( 'Workflow copied.' ) ).toBeTruthy();
		act( () => {
			vi.advanceTimersByTime( 1000 );
		} );
		expect( screen.queryByText( 'Workflow copied.' ) ).toBeNull();
		Reflect.deleteProperty( document, 'execCommand' );
	} );

	it( 'offers the GitHub Pages guide on the first run', async () => {
		vi.mocked( api.status ).mockResolvedValue( state() );
		vi.mocked( api.source ).mockResolvedValue( sourceState() );
		render( <App /> );

		fireEvent.click(
			await screen.findByRole( 'button', {
				name: 'Set up GitHub Pages instead',
			} )
		);
		// The link asked for the guide, so it arrives open.
		expect(
			(
				await screen.findByRole( 'button', {
					name: 'Set up GitHub Pages',
				} )
			).getAttribute( 'aria-expanded' )
		).toBe( 'true' );
		// Both the source tab and the guide ask for the address.
		expect(
			screen.getAllByText( /Save the website address under Settings/ )
				.length
		).toBeGreaterThan( 0 );
	} );

	it( 'asks for the website address before creating a source', async () => {
		vi.mocked( api.status ).mockResolvedValue( state() );
		vi.mocked( api.source ).mockResolvedValue( sourceState() );
		render( <App /> );

		fireEvent.click(
			await screen.findByRole( 'button', {
				name: 'Set up GitHub Pages instead',
			} )
		);
		const create = await screen.findByRole( 'button', {
			name: 'Create source download',
		} );
		// The source records the address and a build needs it, so there is nothing to create without one.
		expect( create.getAttribute( 'aria-disabled' ) ).toBe( 'true' );
		fireEvent.click( create );
		expect( api.createSource ).not.toHaveBeenCalled();
	} );

	it( 'lists what a rebuild installs and adds a plugin from GitHub', async () => {
		vi.mocked( api.status ).mockResolvedValue( state( { lastBuild } ) );
		vi.mocked( api.source ).mockResolvedValue(
			sourceState( {
				plugins: [
					{
						name: 'Fancy Blocks',
						declaration: {
							source: 'github',
							slug: 'fancy-blocks',
							repository: 'https://github.com/owner/fancy-blocks',
							release: 'v1.0.0',
							asset: 'fancy-blocks.zip',
							sha256: 'a'.repeat( 64 ),
						},
						warning: '',
					},
					{
						name: 'Hello',
						declaration: null,
						warning: 'It is left out.',
					},
				],
			} )
		);
		vi.mocked( api.installPlugin ).mockResolvedValue( { slug: 'more' } );
		render( <App /> );

		fireEvent.click( await screen.findByRole( 'tab', { name: 'Source' } ) );
		expect(
			await screen.findByText(
				'https://github.com/owner/fancy-blocks, release v1.0.0'
			)
		).toBeTruthy();
		expect( screen.getByText( 'Not included' ) ).toBeTruthy();
		expect( screen.getByText( 'It is left out.' ) ).toBeTruthy();
		expect(
			screen.getAllByText( /Plugins that need a server/ ).length
		).toBeGreaterThan( 0 );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Add a plugin from GitHub' } )
		);
		fireEvent.change( screen.getByLabelText( 'Repository URL' ), {
			target: { value: 'https://github.com/owner/more' },
		} );
		fireEvent.change( screen.getByLabelText( 'Release' ), {
			target: { value: 'v2.0.0' },
		} );
		const install = screen.getByRole( 'button', {
			name: 'Install and activate',
		} );
		// Code is not installed until the user says they trust it.
		fireEvent.click( install );
		expect( api.installPlugin ).not.toHaveBeenCalled();
		fireEvent.click( screen.getByLabelText( /I trust this code/ ) );
		await act( async () => {
			fireEvent.click( install );
		} );
		expect( api.installPlugin ).toHaveBeenCalledWith( {
			repository: 'https://github.com/owner/more',
			release: 'v2.0.0',
			asset: '',
			confirm: true,
		} );
		const success = screen.getByText(
			'The plugin "more" is installed and active.'
		);
		expect( success.ownerDocument.activeElement?.contains( success ) ).toBe(
			true
		);
		// The list is read again.
		expect( api.source ).toHaveBeenCalledTimes( 2 );

		// Starting on another plugin takes the message about the last one away.
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Add a plugin from GitHub' } )
		);
		expect(
			screen.queryByText( 'The plugin "more" is installed and active.' )
		).toBeNull();
	} );
} );
