/**
 * Theme and plugin updates offered above the overview, against mocked REST responses.
 */
import {
	fireEvent,
	render,
	screen,
	waitFor,
	within,
} from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { api } from './api';
import { App } from './app';
import { lastBuild, setUpScreen, state, themeUpdate } from './test-helpers';

vi.mock( '@wordpress/a11y', () => ( { speak: vi.fn() } ) );
vi.mock( './api' );
setUpScreen();

describe( 'Theme update', () => {
	beforeEach( () => {
		vi.mocked( api.status ).mockResolvedValue( state( { lastBuild } ) );
		vi.mocked( api.themeUpdate ).mockResolvedValue( themeUpdate );
	} );

	it( 'replaces the theme only after confirmation', async () => {
		vi.mocked( api.updateTheme ).mockResolvedValue( {} );
		render( <App /> );

		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Update theme' } )
		);
		expect( api.updateTheme ).not.toHaveBeenCalled();
		const dialog = await screen.findByRole( 'dialog' );
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Update theme' } )
		);

		expect( api.updateTheme ).toHaveBeenCalledWith( 'v1.3.0', 7 );
		expect(
			( await screen.findAllByText( /is now at v1\.3\.0/ ) ).length
		).toBeGreaterThan( 0 );
		// Focus moves to what replaced the pressed button.
		const { ownerDocument } = screen.getByRole( 'heading', { level: 1 } );
		await waitFor( () =>
			expect( ownerDocument.activeElement?.textContent ).toMatch(
				/is now at v1\.3\.0/
			)
		);
		// The build is asked about again, since it no longer matches the theme.
		expect( api.status ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'shows why an update was refused and keeps offering it', async () => {
		vi.mocked( api.updateTheme ).mockRejectedValue( {
			code: 'staticberg_theme_conflict',
			message: 'The theme was not updated.',
		} );
		render( <App /> );

		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Update theme' } )
		);
		fireEvent.click(
			within( await screen.findByRole( 'dialog' ) ).getByRole( 'button', {
				name: 'Update theme',
			} )
		);

		expect(
			( await screen.findAllByText( 'The theme was not updated.' ) )
				.length
		).toBeGreaterThan( 0 );
		expect(
			screen.getByRole( 'button', { name: 'Update theme' } )
		).toBeTruthy();
	} );

	it( 'leaves the button out for someone who may not install themes', async () => {
		vi.mocked( api.themeUpdate ).mockResolvedValue( {
			...themeUpdate,
			canUpdate: false,
		} );
		render( <App /> );

		expect(
			( await screen.findAllByText( /Theme update available/ ) ).length
		).toBeGreaterThan( 0 );
		expect(
			screen.queryByRole( 'button', { name: 'Update theme' } )
		).toBeNull();
	} );
} );

describe( 'Plugin updates', () => {
	const release = ( slug: string, name: string ) => ( {
		slug,
		name,
		current: 'v1.0.0',
		latest: 'v1.1.0',
		asset: `${ slug }.zip`,
		assetId: 7,
		repository: `https://github.com/example/${ slug }`,
	} );

	beforeEach( () => {
		vi.mocked( api.status ).mockResolvedValue( state( { lastBuild } ) );
		vi.mocked( api.pluginUpdates ).mockResolvedValue( {
			updates: [
				release( 'blocks', 'Blocks' ),
				release( 'icons', 'Icons' ),
			],
			error: '',
			canUpdate: true,
		} );
	} );

	it( 'updates the chosen plugin after confirmation, one at a time', async () => {
		let finish: ( value: object ) => void = () => {};
		vi.mocked( api.updatePlugin ).mockReturnValue(
			new Promise( ( resolve ) => {
				finish = resolve;
			} )
		);
		render( <App /> );

		fireEvent.click(
			await screen.findByRole( 'button', {
				name: 'Update plugin "Blocks"',
			} )
		);
		expect( api.updatePlugin ).not.toHaveBeenCalled();
		fireEvent.click(
			within( await screen.findByRole( 'dialog' ) ).getByRole( 'button', {
				name: 'Update plugin',
			} )
		);

		expect( api.updatePlugin ).toHaveBeenCalledWith(
			'blocks',
			'v1.1.0',
			7
		);
		await waitFor( () =>
			expect(
				screen
					.getByRole( 'button', { name: 'Update plugin "Icons"' } )
					.getAttribute( 'aria-disabled' )
			).toBe( 'true' )
		);
		finish( {} );
		expect(
			(
				await screen.findAllByText(
					/The plugin "Blocks" is now at v1\.1\.0/
				)
			).length
		).toBeGreaterThan( 0 );
		await waitFor( () => expect( api.status ).toHaveBeenCalledTimes( 2 ) );
	} );

	it( 'says when GitHub could not be asked', async () => {
		vi.mocked( api.pluginUpdates ).mockResolvedValue( {
			updates: [],
			error: 'GitHub could not be reached.',
			canUpdate: true,
		} );
		render( <App /> );

		expect(
			(
				await screen.findAllByText(
					/Could not check for plugin updates\. GitHub could not be reached/
				)
			).length
		).toBeGreaterThan( 0 );
	} );
} );
