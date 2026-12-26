/**
 * Prints the public address a Staticberg source says it is published at.
 *
 * The address is the `destination` field of `.staticberg/site.json`. It is read here, before any build, so that a
 * source without one fails in seconds instead of after the build environment has started, and so that the same
 * address reaches the build and the HTTP check. Whether it can be a site's address is decided by the build itself.
 *
 * Usage: node scripts/read-destination.mjs <source-directory>
 *
 * Prints the address, or nothing when the source gives none. Exits 1 when the source or its file cannot be read.
 *
 * @package
 */

import fs from 'node:fs';
import path from 'node:path';

/**
 * Reads the `destination` of a source.
 *
 * @param {string} directory Source directory, with `.staticberg/site.json` inside.
 * @return {string} The address, or an empty string when the file does not give one.
 * @throws {Error} When the file is missing, is not JSON, or has a `destination` that is not text.
 */
export function readDestination( directory ) {
	const file = path.join( directory, '.staticberg', 'site.json' );
	let document;
	try {
		document = JSON.parse( fs.readFileSync( file, 'utf8' ) );
	} catch ( error ) {
		if ( error.code === 'ENOENT' ) {
			throw new Error(
				`${ file } is missing, so this is not a Staticberg source. Check out the source repository before this step, or set the source input.`
			);
		}
		throw new Error( `${ file } could not be read: ${ error.message }` );
	}
	const destination = document?.destination;
	if ( destination === undefined ) {
		return '';
	}
	if ( typeof destination !== 'string' ) {
		throw new Error( `The "destination" in ${ file } must be text.` );
	}

	return destination.trim();
}

// Runs only as a command, so a test can import readDestination.
if ( import.meta.url === new URL( process.argv[ 1 ], 'file:' ).href ) {
	try {
		process.stdout.write( readDestination( process.argv[ 2 ] ?? '' ) );
	} catch ( error ) {
		process.stderr.write( `${ error.message }\n` );
		process.exitCode = 1;
	}
}
