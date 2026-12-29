/**
 * Behaviour of the admin screen against mocked REST responses.
 */
import {
	act,
	cleanup,
	fireEvent,
	render,
	screen,
	waitFor,
	within,
} from '@testing-library/react';
import { speak } from '@wordpress/a11y';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { api } from './api';
import { App } from './app';
import { IMPORT_CHECK_MS } from './follow-import';
import type {
	BuildState,
	ImportRun,
	ImportState,
	ImportUpload,
	Job,
	LastBuild,
} from './types';

vi.mock( '@wordpress/a11y', () => ( { speak: vi.fn() } ) );

vi.mock( './api', async ( importOriginal ) => ( {
	...( await importOriginal< typeof import( './api' ) >() ),
	api: {
		status: vi.fn(),
		start: vi.fn(),
		saveSettings: vi.fn(),
		advance: vi.fn(),
		cancel: vi.fn(),
		source: vi.fn(),
		createSource: vi.fn(),
		importState: vi.fn(),
		uploadSource: vi.fn(),
		discardUpload: vi.fn(),
		installTheme: vi.fn(),
		importSource: vi.fn(),
		themeUpdate: vi.fn(),
		pluginUpdates: vi.fn(),
		updatePlugin: vi.fn(),
		updateTheme: vi.fn(),
		installPlugin: vi.fn(),
	},
} ) );
vi.mock( '@wordpress/a11y', () => ( { speak: vi.fn() } ) );

const job: Job = {
	id: 'a',
	status: 'running',
	stage: 'render',
	done: 1,
	total: 4,
	current: '/about/',
	destinationUrl: 'https://example.com/blog/',
	startedAt: 1700000000,
	updatedAt: 1700000000,
	message: '',
	problems: [],
};
const lastBuild: LastBuild = {
	id: 'b',
	destinationUrl: 'https://example.com/blog/',
	startedAt: 1700000000,
	finishedAt: 1700000100,
	pageCount: 4,
	bytes: 2 * 1024 * 1024,
	routes: [],
	warnings: [],
	problems: [],
	downloadUrl: 'https://example.com/download',
	changes: { total: 0, items: [] },
};
const settings = (
	destinationUrl: string,
	overrides: Partial< BuildState[ 'settings' ] > = {}
): BuildState[ 'settings' ] => ( {
	destinationUrl,
	search: false,
	searchAvailable: true,
	...overrides,
} );
const state = ( overrides: Partial< BuildState > = {} ): BuildState => ( {
	job: null,
	lastBuild: null,
	runsInBackground: true,
	settings: settings( overrides.lastBuild ? lastBuild.destinationUrl : '' ),
	...overrides,
} );

const importState = (
	overrides: Partial< ImportState > = {}
): ImportState => ( {
	available: false,
	reason: 'This site already has content.',
	sampleContent: false,
	maxUploadBytes: 8 * 1024 * 1024,
	import: null,
	...overrides,
} );
const upload: ImportUpload = {
	id: 'abc',
	title: 'Old site',
	destination: 'https://old.example/site/',
	replaces: '',
	counts: {
		posts: 2,
		pages: 1,
		categories: 0,
		tags: 0,
		media: 0,
		templates: 0,
		parts: 0,
		patterns: 0,
		menus: 0,
		fonts: 0,
		documents: 0,
	},
	theme: {
		slug: 'mytheme',
		origin: 'https://example.com/mytheme.zip',
		change: 'install',
	},
	plugins: [],
	sampleContent: true,
};

const noThemeUpdate = { update: null, error: '', canUpdate: true };
const themeUpdate = {
	update: {
		name: 'Ollie',
		current: 'v1.2.0',
		latest: 'v1.3.0',
		asset: 'theme.zip',
		assetId: 7,
		repository: 'https://github.com/example/theme',
	},
	error: '',
	canUpdate: true,
};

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

beforeEach( () => {
	// The tabs measure themselves; jsdom has no layout to measure.
	vi.stubGlobal(
		'ResizeObserver',
		class {
			observe() {}
			unobserve() {}
			disconnect() {}
		}
	);
	vi.mocked( api.advance ).mockReturnValue( new Promise( () => {} ) );
	vi.mocked( api.importState ).mockResolvedValue( importState() );
	vi.mocked( api.themeUpdate ).mockResolvedValue( noThemeUpdate );
	vi.mocked( api.pluginUpdates ).mockResolvedValue( {
		updates: [],
		error: '',
		canUpdate: true,
	} );
} );
afterEach( () => {
	cleanup();
	vi.useRealTimers();
	vi.resetAllMocks();
} );

describe( 'App', () => {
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

	it( 'asks where the theme comes from, then offers the source and the guide', async () => {
		const source = {
			theme: {
				name: 'Field Theme',
				needed: true,
				message: '',
				recorded: null,
			},
			plugins: [],
			canInstallPlugins: true,
			workflow: 'name: Staticberg site',
			download: null,
			summary: null,
		};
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
				categories: 1,
				tags: 0,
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
			screen.getByText( '2 posts, 1 page, 1 category or tag' )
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
		const source = {
			theme: {
				name: 'Field Theme',
				needed: false,
				message: '',
				recorded: { source: 'wordpress.org' as const },
			},
			plugins: [],
			canInstallPlugins: true,
			workflow: 'name: Staticberg site',
			download: {
				createdAt: 1700000000,
				url: 'https://example.com/source',
			},
			summary: {
				...upload.counts,
				warnings: [ 'One plugin is not part of source.' ],
			},
		};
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
		vi.mocked( api.source ).mockResolvedValue( {
			theme: {
				name: 'Field Theme',
				needed: false,
				message: '',
				recorded: null,
			},
			plugins: [],
			canInstallPlugins: true,
			workflow: 'name: Staticberg site',
			download: null,
			summary: null,
		} );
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
		vi.mocked( api.source ).mockResolvedValue( {
			theme: {
				name: 'Field Theme',
				needed: false,
				message: '',
				recorded: null,
			},
			plugins: [],
			canInstallPlugins: true,
			workflow: 'name: Staticberg site',
			download: null,
			summary: null,
		} );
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
		vi.mocked( api.source ).mockResolvedValue( {
			theme: {
				name: 'Field Theme',
				needed: false,
				message: '',
				recorded: null,
			},
			plugins: [],
			canInstallPlugins: true,
			workflow: 'name: Staticberg site',
			download: null,
			summary: null,
		} );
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

	it( 'lists what a rebuild installs and adds a plugin from GitHub', async () => {
		vi.mocked( api.status ).mockResolvedValue( state( { lastBuild } ) );
		vi.mocked( api.source ).mockResolvedValue( {
			theme: {
				name: 'Field Theme',
				needed: false,
				message: '',
				recorded: null,
			},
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
			canInstallPlugins: true,
			workflow: 'name: Staticberg site',
			download: null,
			summary: null,
		} );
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

		vi.mocked( api.source ).mockResolvedValue( {
			theme: {
				name: 'Theme',
				needed: false,
				message: '',
				recorded: null,
			},
			plugins: [],
			canInstallPlugins: false,
			workflow: '',
			download: null,
			summary: null,
		} );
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
