import {
	cleanup,
	fireEvent,
	render,
	screen,
	waitFor,
} from '@testing-library/react';
import '@testing-library/jest-dom/vitest';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ExportApp } from './app';

vi.mock( '@wordpress/components', async () => {
	const { createElement } = await import( 'react' );
	const passthrough = ( { children }: { children?: React.ReactNode } ) =>
		createElement( 'div', null, children );
	return {
		Button: ( props: React.ButtonHTMLAttributes< HTMLButtonElement > ) =>
			createElement( 'button', props, props.children ),
		Card: passthrough,
		CardBody: passthrough,
		Flex: passthrough,
		Notice: ( { children }: { children?: React.ReactNode } ) =>
			createElement( 'div', { role: 'alert' }, children ),
		TextControl: ( props: {
			className: string;
			label: string;
			name: string;
			type: string;
			value: string;
			placeholder: string;
			required: boolean;
			onChange: ( value: string ) => void;
		} ) =>
			createElement(
				'label',
				null,
				props.label,
				createElement( 'input', {
					className: props.className,
					'aria-label': props.label,
					name: props.name,
					type: props.type,
					value: props.value,
					placeholder: props.placeholder,
					required: props.required,
					onChange: (
						event: React.ChangeEvent< HTMLInputElement >
					) => props.onChange( event.target.value ),
				} )
			),
	};
} );

vi.mock( '@wordpress/i18n', () => ( {
	__: ( text: string ) => text,
} ) );

describe( 'Staticberg export form', () => {
	afterEach( () => {
		cleanup();
		vi.restoreAllMocks();
	} );

	beforeEach( () => {
		window.staticbergAdmin = {
			actionUrl: '/wp-admin/admin-post.php',
			nonce: 'test-nonce',
			error: '',
			sourceNonce: 'source-nonce',
			sourceError: '',
			sourceNotice: '',
			hasSource: false,
		};
		vi.restoreAllMocks();
		vi.unstubAllGlobals();
	} );

	it( 'renders required destination, action, and nonce fields', () => {
		render( <ExportApp /> );

		const input = screen.getByLabelText( 'Published destination URL' );
		expect( input ).toBeRequired();
		expect( screen.getByRole( 'form' ) ).toHaveAttribute(
			'action',
			'/wp-admin/admin-post.php'
		);
		expect(
			screen.getByRole( 'button', { name: 'Build and download ZIP' } )
		).toBeInTheDocument();
		expect(
			(
				screen
					.getByRole( 'form', { name: 'Static site export' } )
					.querySelector(
						'input[name="action"]'
					) as HTMLInputElement
			).value
		).toBe( 'staticberg_export_homepage' );
		expect(
			(
				screen
					.getByRole( 'form', { name: 'Static site export' } )
					.querySelector(
						'input[name="_wpnonce"]'
					) as HTMLInputElement
			).value
		).toBe( 'test-nonce' );
		expect(
			screen.getByRole( 'button', { name: 'Download source ZIP' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Import source ZIP' } )
		).toBeInTheDocument();
		expect(
			document.querySelector( 'input[name="source_zip"]' )
		).toHaveAttribute( 'accept', '.zip,application/zip' );
	} );

	it( 'disables source import when the workspace is already linked', () => {
		window.staticbergAdmin.hasSource = true;
		render( <ExportApp /> );

		expect(
			screen.getByRole( 'button', { name: 'Import source ZIP' } )
		).toBeDisabled();
		expect( screen.getByLabelText( 'Source ZIP file' ) ).toBeDisabled();
		expect(
			screen.getByText(
				'Import is disabled because this workspace is already linked to a source.'
			)
		).toBeInTheDocument();
	} );

	it( 'confirms the first source export before linking and adopting workspace content', () => {
		const confirm = vi.spyOn( window, 'confirm' ).mockReturnValue( false );
		render( <ExportApp /> );
		const button = screen.getByRole( 'button', { name: 'Download source ZIP' } );
		const form = button.closest( 'form' );

		expect( fireEvent.submit( form! ) ).toBe( false );
		expect( confirm ).toHaveBeenCalledWith(
			'First export will link this workspace and adopt supported published content and settings into a new source. Continue?'
		);
	} );

	it( 'shows a translated validation error without submitting an invalid URL', () => {
		const fetchMock = vi.fn();
		vi.stubGlobal( 'fetch', fetchMock );
		render( <ExportApp /> );
		fireEvent.change(
			screen.getByLabelText( 'Published destination URL' ),
			{
				target: { value: 'ftp://example.com/site/' },
			}
		);
		fireEvent.submit( screen.getByRole( 'form' ) );

		expect( screen.getByRole( 'alert' ) ).toHaveTextContent(
			'Enter a valid HTTP or HTTPS destination URL.'
		);
		expect( fetchMock ).not.toHaveBeenCalled();
	} );

	it( 'prevents duplicate requests and reenables the button after the ZIP is ready', async () => {
		let finishRequest!: ( response: Response ) => void;
		const request = new Promise< Response >( ( resolve ) => {
			finishRequest = resolve;
		} );
		const fetchMock = vi.fn( () => request );
		vi.stubGlobal( 'fetch', fetchMock );
		Object.defineProperty( URL, 'createObjectURL', {
			configurable: true,
			value: vi.fn( () => 'blob:staticberg-export' ),
		} );
		const click = vi
			.spyOn( HTMLAnchorElement.prototype, 'click' )
			.mockImplementation( () => {} );
		render( <ExportApp /> );
		fireEvent.change(
			screen.getByLabelText( 'Published destination URL' ),
			{
				target: { value: 'https://example.com/site/' },
			}
		);
		const form = screen.getByRole( 'form' );
		fireEvent.submit( form );
		fireEvent.submit( form );

		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
		expect( fetchMock ).toHaveBeenCalledWith(
			'/wp-admin/admin-post.php',
			expect.objectContaining( { method: 'POST' } )
		);
		expect(
			screen.getByRole( 'button', { name: 'Building export…' } )
		).toBeDisabled();
		finishRequest( {
			ok: true,
			headers: { get: () => 'application/zip' },
			blob: async () => new Blob( [ 'zip data' ] ),
		} as unknown as Response );
		await waitFor( () =>
			expect(
				screen.getByRole( 'button', { name: 'Build and download ZIP' } )
			).toBeEnabled()
		);
		expect( click ).toHaveBeenCalledOnce();
	} );

	it( 'displays a server-side build failure', async () => {
		vi.stubGlobal(
			'fetch',
			vi.fn( async () => ( {
				ok: false,
				headers: { get: () => 'application/json' },
				json: async () => ( {
					data: { message: 'The static export could not be built.' },
				} ),
			} ) )
		);
		render( <ExportApp /> );
		fireEvent.change(
			screen.getByLabelText( 'Published destination URL' ),
			{
				target: { value: 'https://example.com/site/' },
			}
		);
		fireEvent.submit( screen.getByRole( 'form' ) );

		expect( await screen.findByRole( 'alert' ) ).toHaveTextContent(
			'The static export could not be built.'
		);
	} );

	it( 'shows a useful fallback when WordPress returns an HTML error page', async () => {
		vi.stubGlobal(
			'fetch',
			vi.fn( async () => ( {
				ok: false,
				redirected: false,
				headers: { get: () => 'text/html; charset=UTF-8' },
			} ) )
		);
		render( <ExportApp /> );
		fireEvent.change(
			screen.getByLabelText( 'Published destination URL' ),
			{
				target: { value: 'https://example.com/site/' },
			}
		);
		fireEvent.submit( screen.getByRole( 'form' ) );

		expect( await screen.findByRole( 'alert' ) ).toHaveTextContent(
			'The server returned an unexpected response. Refresh the page and try again.'
		);
	} );
} );
