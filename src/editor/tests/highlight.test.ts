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
		expect( read?.text ).toBe( 'a\nbc' );
		expect( read?.nodes.map( ( [ , start ] ) => start ) ).toEqual( [
			0, 2,
		] );
	} );

	it( 'leaves out a break added only for the caret', () => {
		expect(
			readText( editable( 'a<br data-rich-text-padding="true">' ) )?.text
		).toBe( 'a' );
	} );

	it( 'gives up on text with formatting', () => {
		expect( readText( editable( 'a <strong>b</strong>' ) ) ).toBeNull();
	} );
} );
