/**
 * Assembles an installable Staticberg plugin directory in build/staticberg.
 *
 * @package
 */

import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const projectRoot = path.resolve( path.dirname( fileURLToPath( import.meta.url ) ), '..' );
const buildRoot = path.join( projectRoot, 'build' );
const pluginOutput = path.join( buildRoot, 'staticberg' );
const stagingOutput = path.join( buildRoot, `.staticberg-staging-${ process.pid }` );

/**
 * Prepares Composer's production autoloader and runtime files for packaging.
 */
function buildPlugin() {
	execFileSync( 'npm', [ 'run', 'build:admin' ], { cwd: projectRoot, stdio: 'inherit' } );
	fs.mkdirSync( buildRoot, { recursive: true } );
	fs.rmSync( stagingOutput, { recursive: true, force: true } );
	fs.mkdirSync( stagingOutput, { recursive: true } );

	try {
		for ( const file of [ 'staticberg.php', 'uninstall.php', 'README.md', 'composer.json', 'composer.lock' ] ) {
			fs.copyFileSync( path.join( projectRoot, file ), path.join( stagingOutput, file ) );
		}
		const languagesDirectory = path.join( projectRoot, 'languages' );
		if ( fs.existsSync( languagesDirectory ) ) {
			fs.cpSync( languagesDirectory, path.join( stagingOutput, 'languages' ), { recursive: true } );
		}

		// The dashboard's GitHub Pages guide shows this workflow.
		fs.cpSync(
			path.join( projectRoot, 'examples', 'github-pages' ),
			path.join( stagingOutput, 'examples', 'github-pages' ),
			{ recursive: true }
		);

		fs.mkdirSync( path.join( stagingOutput, 'src' ), { recursive: true } );
		for ( const directory of [ 'classes', 'traits', 'search' ] ) {
			fs.cpSync(
				path.join( projectRoot, 'src', directory ),
				path.join( stagingOutput, 'src', directory ),
				{
					recursive: true,
				}
			);
		}
		fs.cpSync( path.join( buildRoot, 'admin' ), path.join( stagingOutput, 'assets', 'admin' ), {
			recursive: true,
		} );
		execFileSync(
			'composer',
			[ 'install', '--no-dev', '--optimize-autoloader', '--working-dir', stagingOutput ],
			{ stdio: 'inherit' }
		);

		fs.rmSync( path.join( stagingOutput, 'composer.json' ) );
		fs.rmSync( path.join( stagingOutput, 'composer.lock' ) );
		fs.rmSync( pluginOutput, { recursive: true, force: true } );
		fs.renameSync( stagingOutput, pluginOutput );
	} finally {
		fs.rmSync( stagingOutput, { recursive: true, force: true } );
	}

	console.log( `Built installable plugin at ${ path.relative( projectRoot, pluginOutput ) }` );
}

buildPlugin();
