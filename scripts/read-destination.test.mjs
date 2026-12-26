/**
 * Tests reading the publishing address from a source.
 *
 * @package
 */

import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { afterEach, describe, expect, it } from 'vitest';
import { readDestination } from './read-destination.mjs';

const directories = [];

/**
 * Creates a source directory whose `.staticberg/site.json` holds the given text.
 *
 * @param {string|null} json File contents, or null for a source without the file.
 * @return {string} The source directory.
 */
function source( json ) {
	const directory = fs.mkdtempSync(
		path.join( os.tmpdir(), 'staticberg-dest-' )
	);
	directories.push( directory );
	fs.mkdirSync( path.join( directory, '.staticberg' ) );
	if ( json !== null ) {
		fs.writeFileSync(
			path.join( directory, '.staticberg', 'site.json' ),
			json
		);
	}

	return directory;
}

afterEach( () => {
	for ( const directory of directories.splice( 0 ) ) {
		fs.rmSync( directory, { recursive: true, force: true } );
	}
} );

describe( 'readDestination', () => {
	it( 'returns the address, without surrounding space', () => {
		expect(
			readDestination(
				source( '{"destination":" https://owner.github.io/project/ "}' )
			)
		).toBe( 'https://owner.github.io/project/' );
	} );

	it( 'returns nothing when the source gives no address', () => {
		expect( readDestination( source( '{"site":{}}' ) ) ).toBe( '' );
	} );

	it( 'refuses an address that is not text', () => {
		expect( () =>
			readDestination( source( '{"destination":5}' ) )
		).toThrow( /must be text/ );
	} );

	it( 'says when the directory is not a source', () => {
		expect( () => readDestination( source( null ) ) ).toThrow(
			/not a Staticberg source/
		);
	} );

	it( 'says when the file is not JSON', () => {
		expect( () => readDestination( source( '{' ) ) ).toThrow(
			/could not be read/
		);
	} );
} );
