/**
 * Packs the zips a pull request preview loads into WordPress Playground.
 *
 * Usage: node pack.mjs <built site> <source directory> <plugin build> <output directory>
 *
 * @package
 */

import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { PLACEHOLDER_URL, rewriteAddress } from './blueprints.mjs';

const here = path.dirname( fileURLToPath( import.meta.url ) );
const [ site, source, plugin, output ] = process.argv
	.slice( 2 )
	.map( ( argument ) => path.resolve( argument ) );
if ( ! output ) {
	throw new Error(
		'Usage: node pack.mjs <built site> <source directory> <plugin build> <output directory>'
	);
}

/**
 * Zips the contents of a directory.
 *
 * @param {string} directory Directory to run in.
 * @param {string} entry     What to add, relative to it.
 * @param {string} name      Zip to write in the output directory, without its extension.
 */
function zip( directory, entry, name ) {
	// -y keeps a symlink as a link: theme code writes the built site, and following one would publish the runner's file.
	execFileSync( 'zip', [ '-qry', path.join( output, `${ name }.zip` ), entry ], {
		cwd: directory,
		stdio: 'inherit',
	} );
}

const host = new URL( PLACEHOLDER_URL ).host;
const textFiles = /\.(html|css|js|json|xml|xsl|txt|svg|webmanifest)$/i;
for ( const entry of fs.readdirSync( site, {
	recursive: true,
	withFileTypes: true,
} ) ) {
	if ( ! entry.isFile() || ! textFiles.test( entry.name ) ) {
		continue;
	}
	const file = path.join( entry.parentPath, entry.name );
	const text = fs.readFileSync( file, 'utf8' );
	const rewritten = rewriteAddress( text );
	if ( rewritten !== text ) {
		fs.writeFileSync( file, rewritten );
	}
	if ( rewritten.includes( host ) ) {
		console.log(
			`::warning::${ path.relative(
				site,
				file
			) } still names the preview's placeholder address, so a link in the static preview may not work.`
		);
	}
}
zip( site, '.', 'site' );

// Only committed files: the source is published, and a checkout can hold files that are not part of it.
execFileSync(
	'git',
	[
		'-C',
		source,
		'archive',
		'--format=zip',
		`--output=${ path.join( output, 'source.zip' ) }`,
		'HEAD',
	],
	{ stdio: 'inherit' }
);

zip( plugin, 'staticberg', 'plugin' );

const helpers = fs.mkdtempSync( path.join( os.tmpdir(), 'staticberg-helpers-' ) );
try {
	const playground = path.join( here, '../.github/playground' );
	fs.mkdirSync( path.join( helpers, 'staticberg-playground' ) );
	fs.copyFileSync(
		path.join( playground, 'loopback.php' ),
		path.join( helpers, 'staticberg-loopback.php' )
	);
	fs.copyFileSync(
		path.join( playground, 'render.php' ),
		path.join( helpers, 'staticberg-playground/render.php' )
	);
	fs.copyFileSync(
		path.join( here, 'wordpress/staticberg-preview.php' ),
		path.join( helpers, 'staticberg-preview.php' )
	);
	zip( helpers, '.', 'helpers' );
} finally {
	fs.rmSync( helpers, { recursive: true, force: true } );
}
