/**
 * The published copy button. The script runs when imported, so each test builds its page first.
 */
import { readdirSync, readFileSync } from 'node:fs';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const ICONS = 'src/frontend/icons';

/**
 * Reads one of the files PHP passes to the script.
 *
 * @param {string} name File name without its extension.
 * @return {string} SVG markup.
 */
const icon = ( name ) => readFileSync( `${ ICONS }/${ name }.svg`, 'utf8' );

/**
 * Builds a page with one code block and runs the script on it.
 *
 * @param {Function} writeText Stands in for the clipboard.
 * @param {string}   code      Contents of the block.
 * @return {Promise<HTMLButtonElement|null>} The added button.
 */
async function load(
	writeText,
	code = '<span class="hl-keyword">npm</span> test\n'
) {
	document.body.innerHTML = `<pre class="staticberg-code" data-copy="Copy" data-copied="Copied" data-copy-failed="Copy failed"><code>${ code }</code></pre>`;
	Object.defineProperty( navigator, 'clipboard', {
		configurable: true,
		value: { writeText },
	} );
	window.staticbergCodeIcons = {
		copy: icon( 'copy' ),
		check: icon( 'check' ),
		failed: icon( 'close-small' ),
	};
	vi.resetModules();
	await import( '../../src/frontend/code.js' );
	return document.querySelector( 'button' );
}

describe( 'Copy button', () => {
	beforeEach( () => vi.useFakeTimers() );
	afterEach( () => vi.useRealTimers() );

	it( 'copies the text, shows a tick, and goes back', async () => {
		const writeText = vi.fn().mockResolvedValue();
		const button = await load( writeText );
		expect( button.getAttribute( 'aria-label' ) ).toBe( 'Copy' );

		button.click();
		await vi.advanceTimersByTimeAsync( 0 );

		expect( writeText ).toHaveBeenCalledWith( 'npm test' );
		expect( button.classList.contains( 'is-copied' ) ).toBe( true );
		expect( document.querySelector( '[role="status"]' ).textContent ).toBe(
			'Copied'
		);

		await vi.advanceTimersByTimeAsync( 2000 );
		expect( button.classList.contains( 'is-copied' ) ).toBe( false );
		expect( button.title ).toBe( 'Copy' );
	} );

	it( 'says when copying fails', async () => {
		const button = await load( vi.fn().mockRejectedValue( new Error() ) );

		button.click();
		await vi.advanceTimersByTimeAsync( 0 );

		expect( button.classList.contains( 'is-failed' ) ).toBe( true );
		expect( button.title ).toBe( 'Copy failed' );
	} );

	it( 'draws an icon for each state, with paths the styles can animate', async () => {
		const button = await load( vi.fn() );
		const icons = [ ...button.querySelectorAll( 'svg' ) ];

		expect( icons.map( ( svg ) => svg.classList[ 1 ] ) ).toEqual( [
			'staticberg-code__icon--copy',
			'staticberg-code__icon--check',
			'staticberg-code__icon--failed',
		] );
		expect( button.querySelectorAll( 'path[vector-effect]' ) ).toHaveLength(
			0
		);
		expect(
			button.querySelectorAll( 'path:not([pathLength="1"])' )
		).toHaveLength( 0 );
	} );

	it( 'adds no button to an empty block', async () => {
		expect( await load( vi.fn(), '\n' ) ).toBeNull();
	} );
} );

describe( 'Icons', () => {
	// The files are copies, so this fails when an update of the package redraws one.
	it.each( readdirSync( ICONS ) )(
		'%s is that of @wordpress/icons',
		( file ) => {
			expect( readFileSync( `${ ICONS }/${ file }`, 'utf8' ) ).toBe(
				readFileSync(
					`node_modules/@wordpress/icons/src/library/${ file }`,
					'utf8'
				)
			);
		}
	);
} );
