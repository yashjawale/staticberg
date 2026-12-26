/**
 * Serves a finished static site the way GitHub Pages does and checks it over HTTP.
 *
 * WordPress is not involved: the output directory is the only input. The check complements the file-based
 * validation in `wp staticberg ci-build` by requesting every route, every local link and asset, and a missing path.
 *
 * Usage: node scripts/check-static-site.mjs --output <dir> [--destination <url>] [--expect <route-file>]...
 *
 * The address the site was built for is read from the output's manifest. `--destination` overrides it, for checking
 * the output as if it were published elsewhere.
 *
 * @package
 */

/* eslint-disable no-console -- This command-line script reports its results through the console. */

import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { parseArgs } from 'node:util';

// Link relations a visitor or browser follows; REST, oEmbed, and comment-feed advertisements are deliberately not among them.
const FOLLOWED_RELATIONS =
	/\b(stylesheet|icon|canonical|next|prev|preload|modulepreload)\b/i;

/**
 * Reads the command line.
 *
 * @param {string[]} argv Arguments after the script name.
 * @return {{output: string, destination: string|undefined, expected: string[]}} Parsed options; the address is not yet resolved.
 */
function parseArguments( argv ) {
	const { values } = parseArgs( {
		args: argv,
		options: {
			output: { type: 'string' },
			destination: { type: 'string' },
			expect: { type: 'string', multiple: true, default: [] },
		},
	} );
	if ( ! values.output ) {
		throw new Error( '--output is required.' );
	}

	return {
		output: path.resolve( values.output ),
		destination: values.destination,
		expected: values.expect,
	};
}

/**
 * Chooses the address to check against: the one given, else the one the build recorded in the manifest.
 *
 * @param {string|undefined}       given    Address from the command line.
 * @param {{destination?: string}} manifest Build manifest.
 * @return {URL} The address, with a trailing slash on its path.
 */
function chooseDestination( given, manifest ) {
	const address = given || manifest.destination;
	if ( ! address ) {
		throw new Error(
			'The output does not record its address, so pass --destination.'
		);
	}
	const destination = new URL( address );
	if ( ! destination.pathname.endsWith( '/' ) ) {
		destination.pathname += '/';
	}

	return destination;
}

/**
 * Creates a server that answers like a static host publishing the output under the destination's path.
 *
 * A directory is served by its `index.html`, a directory requested without a trailing slash is redirected to
 * the slash form, and anything else missing gets `404.html` with status 404. Paths outside the project path
 * belong to some other site, so they get a bare 404. Only this script's own requests reach it, over loopback.
 *
 * @param {string} output       Output directory.
 * @param {string} basePath     Destination path, with leading and trailing slash.
 * @param {string} notFoundPage Contents of the output's `404.html`.
 * @return {http.Server} Server, not yet listening.
 */
function createHost( output, basePath, notFoundPage ) {
	const statFile = ( file ) => fs.statSync( file, { throwIfNoEntry: false } );

	return http.createServer( ( request, response ) => {
		const requested = new URL( request.url, 'http://host' ).pathname;
		if ( ! requested.startsWith( basePath ) ) {
			response.writeHead( 404 ).end( 'Not part of this site' );
			return;
		}
		const file = path.join(
			output,
			decodeURIComponent( requested.slice( basePath.length ) )
		);
		const stat = statFile( file );
		if ( stat?.isDirectory() && ! requested.endsWith( '/' ) ) {
			response.writeHead( 301, { Location: requested + '/' } ).end();
			return;
		}
		const served = stat?.isDirectory()
			? path.join( file, 'index.html' )
			: file;
		if ( statFile( served )?.isFile() ) {
			response.writeHead( 200 ).end( fs.readFileSync( served ) );
			return;
		}
		response.writeHead( 404 ).end( notFoundPage );
	} );
}

/**
 * Converts a route's output file to the URL path a visitor requests.
 *
 * @param {string} route Output-relative file, such as `blog/page/2/index.html`.
 * @return {string} Path below the destination, such as `blog/page/2/`.
 */
function routeToPath( route ) {
	return route.replace( /(^|\/)index\.html$/, '$1' );
}

/**
 * Reads a quoted attribute from one start tag.
 *
 * @param {string} tag Start tag markup.
 * @param {string} key Attribute name.
 * @return {string|undefined} The attribute value, if the tag has it.
 */
function getAttribute( tag, key ) {
	const match = tag.match(
		new RegExp( `\\s${ key }\\s*=\\s*(?:"([^"]*)"|'([^']*)')`, 'i' )
	);

	return match && ( match[ 1 ] ?? match[ 2 ] );
}

/**
 * Lists the URLs a page asks a visitor's browser to fetch or follow.
 *
 * @param {string} html Page markup.
 * @param {URL}    page The page's own URL, which relative references resolve against.
 * @return {URL[]} Absolute URLs, without fragments.
 */
function findReferences( html, page ) {
	const references = [];
	for ( const match of html.matchAll(
		/<(a|link|script|img|source|video|audio)\b[^>]*>/gi
	) ) {
		const tag = match[ 0 ];
		const name = match[ 1 ].toLowerCase();
		const target = getAttribute(
			tag,
			name === 'a' || name === 'link' ? 'href' : 'src'
		);
		if (
			! target ||
			target.startsWith( '#' ) ||
			( name === 'link' &&
				! FOLLOWED_RELATIONS.test( getAttribute( tag, 'rel' ) ?? '' ) )
		) {
			continue;
		}
		try {
			const url = new URL( target.replaceAll( '&amp;', '&' ), page );
			url.hash = '';
			references.push( url );
		} catch {
			// An unparseable reference cannot be requested; the file-based validation reports it.
		}
	}

	return references;
}

/**
 * Runs every check and prints the problems.
 *
 * @return {Promise<number>} Process exit status.
 */
async function main() {
	const {
		output,
		destination: given,
		expected,
	} = parseArguments( process.argv.slice( 2 ) );
	const manifest = JSON.parse(
		fs.readFileSync(
			path.join( output, 'staticberg-manifest.json' ),
			'utf8'
		)
	);
	const destination = chooseDestination( given, manifest );
	const notFoundPage = fs.readFileSync(
		path.join( output, '404.html' ),
		'utf8'
	);
	const problems = expected
		.filter( ( route ) => ! manifest.routes.includes( route ) )
		.map(
			( route ) => `Expected route ${ route } is not in the manifest.`
		);
	const server = createHost( output, destination.pathname, notFoundPage );
	await new Promise( ( resolve ) =>
		server.listen( 0, '127.0.0.1', resolve )
	);
	const host = `http://127.0.0.1:${ server.address().port }`;

	// Requests go to the local host, but the destination's origin is what pages and feeds name.
	const get = async ( url, method = 'GET' ) => {
		const local = new URL( url.pathname + url.search, host );
		const response = await fetch( local, { method, redirect: 'manual' } );

		return response.status === 301
			? get( new URL( response.headers.get( 'location' ), host ), method )
			: response;
	};

	// Every route is fetched below, so a link to one needs no second request.
	const checked = new Set(
		manifest.routes.map(
			( route ) => new URL( routeToPath( route ), destination ).pathname
		)
	);
	let linkCount = 0;
	try {
		for ( const route of manifest.routes ) {
			const url = new URL( routeToPath( route ), destination );
			const response = await get( url );
			if ( response.status !== 200 ) {
				problems.push(
					`${ url.pathname } returned ${ response.status }, expected 200.`
				);
				continue;
			}
			const body = await response.text();
			if (
				route.endsWith( '.xml' ) &&
				! body.includes( destination.href )
			) {
				problems.push(
					`${ route } does not use the production URL ${ destination.href }.`
				);
			}
			if ( ! route.endsWith( '.html' ) ) {
				continue;
			}
			// Other origins are never fetched, and mailto:, tel:, and similar have no origin to match.
			for ( const reference of findReferences( body, url ) ) {
				if (
					reference.origin !== destination.origin ||
					checked.has( reference.pathname )
				) {
					continue;
				}
				checked.add( reference.pathname );
				linkCount++;
				const linked = await get( reference, 'HEAD' );
				if ( linked.status !== 200 ) {
					problems.push(
						`${ route } links to ${ reference.pathname }, which returned ${ linked.status }.`
					);
				}
			}
		}

		// A path that does not exist must get the site's own 404 page with a 404 status.
		const missing = await get(
			new URL( 'staticberg-missing-page/', destination )
		);
		if (
			missing.status !== 404 ||
			( await missing.text() ) !== notFoundPage
		) {
			problems.push(
				'A missing path does not return the site 404.html with status 404.'
			);
		}
	} finally {
		server.close();
	}

	console.log(
		`Checked ${ manifest.routes.length } routes and ${ linkCount } more local links over HTTP at ${ destination.pathname }.`
	);
	for ( const problem of problems ) {
		console.error( `Error: ${ problem }` );
	}

	return problems.length > 0 ? 1 : 0;
}

try {
	process.exitCode = await main();
} catch ( error ) {
	console.error( `Error: ${ error.message }` );
	process.exitCode = 1;
}
