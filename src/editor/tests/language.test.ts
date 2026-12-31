/**
 * The language of a code block as a class.
 */
import { describe, expect, it } from 'vitest';
import { getLanguage, setLanguage } from '../language';

describe( 'Code block language', () => {
	it( 'reads the language among other classes', () => {
		expect( getLanguage( 'wide language-js' ) ).toBe( 'js' );
		expect( getLanguage( 'wide' ) ).toBe( '' );
		expect( getLanguage() ).toBe( '' );
	} );

	it( 'replaces the language and keeps the other classes', () => {
		expect( setLanguage( 'wide language-js', 'php' ) ).toBe(
			'wide language-php'
		);
	} );

	it( 'leaves no class attribute when nothing is left', () => {
		expect( setLanguage( 'language-js', '' ) ).toBeUndefined();
		expect( setLanguage( undefined, '' ) ).toBeUndefined();
	} );
} );
