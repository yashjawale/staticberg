/**
 * The published copy button. The script runs when imported, so each test builds its page first.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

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

	it( 'adds no button to an empty block', async () => {
		expect( await load( vi.fn(), '\n' ) ).toBeNull();
	} );
} );
