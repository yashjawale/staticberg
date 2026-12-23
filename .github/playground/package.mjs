/**
 * Zips the built plugin and writes a Playground blueprint that installs it.
 *
 * Usage, after `npm run build`: node package.mjs <URL the zip will be served from> <output directory>
 *
 * @package
 */

import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname( fileURLToPath( import.meta.url ) );
const [ zipUrl, outputArgument ] = process.argv.slice( 2 );
if ( ! zipUrl || ! outputArgument ) {
	throw new Error( 'Usage: node package.mjs <zip URL> <output directory>' );
}
const output = path.resolve( outputArgument );
fs.mkdirSync( output, { recursive: true } );
execFileSync( 'zip', [ '-qr', path.join( output, 'staticberg.zip' ), 'staticberg' ], {
	cwd: path.resolve( here, '../../build' ),
	stdio: 'inherit',
} );

const blueprint = JSON.parse( fs.readFileSync( path.join( here, 'blueprint.json' ), 'utf8' ) );
for ( const step of blueprint.steps ) {
	if ( step.step === 'writeFile' ) {
		// The must-use files are embedded, so a preview always runs the versions from its own commit.
		const source = path.basename( step.path ).replace( 'staticberg-', '' );
		step.data = fs.readFileSync( path.join( here, source ), 'utf8' );
	} else if ( step.step === 'installPlugin' ) {
		step.pluginData.url = zipUrl;
	}
}
fs.writeFileSync( path.join( output, 'blueprint.json' ), JSON.stringify( blueprint, null, '\t' ) + '\n' );
