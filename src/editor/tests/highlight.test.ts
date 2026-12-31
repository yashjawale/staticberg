/**
 * Where the editor's colors go.
 */
import { describe, expect, it } from 'vitest';
import { getTokens, readText } from '../highlight';

/**
 * Makes the editable element of a code block.
 *
 * @param html Contents as the editor writes them.
 * @return The element.
 */
function editable( html: string ): Element {
	const element = document.createElement( 'code' );
	element.innerHTML = html;
	return element;
}

describe( 'getTokens', () => {
	it( 'places tokens by the text they cover', () => {
		expect(
			getTokens(
				'\n&lt;a <span class="hl-keyword">if</span> <span class="hl-comment">// <span class="hl-type">x</span></span>'
			)
		).toEqual( [
			{ start: 4, end: 6, name: 'hl-keyword' },
			{ start: 7, end: 10, name: 'hl-comment' },
			{ start: 10, end: 11, name: 'hl-type' },
		] );
	} );
} );

describe( 'readText', () => {
	it( 'counts a line break element as a line break', () => {
		const read = readText(
			editable( 'a<br data-rich-text-line-break="true">bc' )
		);
		expect( read.text ).toBe( 'a\nbc' );
		expect( read.parts.map( ( { start } ) => start ) ).toEqual( [ 0, 2 ] );
	} );

	it( 'leaves out a break added only for the caret', () => {
		expect(
			readText( editable( 'a<br data-rich-text-padding="true">' ) ).text
		).toBe( 'a' );
	} );

	it( 'reads through formatting', () => {
		const read = readText(
			editable( 'a <strong>b <em>c</em></strong> d' )
		);
		expect( read.text ).toBe( 'a b c d' );
		expect( read.parts.map( ( { start } ) => start ) ).toEqual( [
			0, 2, 4, 5,
		] );
	} );

	it( 'leaves out what the editor adds for itself', () => {
		const read = readText(
			editable(
				'\uFEFFa\uFEFFb<span data-rich-text-comment="x"><span>x</span></span>'
			)
		);
		expect( read.text ).toBe( 'ab' );
		expect( read.parts.map( ( { from } ) => from ) ).toEqual( [ 1, 3 ] );
	} );
} );
