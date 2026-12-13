/**
 * Serves a finished static site the way GitHub Pages does and checks it over HTTP.
 *
 * WordPress is not involved: the output directory is the only input. The check complements the file-based
 * validation in `wp staticberg ci-build` by requesting every route, every local link and asset, and a missing path.
 *
 * Usage: node scripts/check-static-site.mjs --output <dir> --destination <url> [--expect <route-file>]...
 *
 * @package
 */

/* eslint-disable no-console -- This command-line script reports its results through the console. */

import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';

const CONTENT_TYPES = {
	'.html': 'text/html; charset=utf-8',
	'.xml': 'application/xml; charset=utf-8',
	'.css': 'text/css; charset=utf-8',
	'.js': 'text/javascript; charset=utf-8',
	'.json': 'application/json; charset=utf-8',
	'.txt': 'text/plain; charset=utf-8',
	'.svg': 'image/svg+xml',
};

// Link relations a visitor or browser follows; REST, oEmbed, and comment-feed advertisements are deliberately not among them.
const FOLLOWED_RELATIONS =
	/\b(stylesheet|icon|canonical|next|prev|preload|modulepreload)\b/i;

/**
 * Reads the command line.
 *
 * @param {string[]} argv Arguments after the script name.
 * @return {{output: string, destination: URL, expected: string[]}} Parsed options.
 */
function parseArguments( argv ) {
	const options = { expected: [] };
	for ( let index = 0; index < argv.length; index += 2 ) {
		const name = argv[ index ];
		const value = argv[ index + 1 ];
		if (
			! value ||
			! [ '--output', '--destination', '--expect' ].includes( name )
		) {
			throw new Error(
				`Unexpected argument ${ name }. Usage: --output <dir> --destination <url> [--expect <route-file>]...`
			);
		}
		if ( name === '--expect' ) {
			options.expected.push( value );
		} else {
			options[ name.slice( 2 ) ] = value;
		}
	}
	if ( ! options.output || ! options.destination ) {
		throw new Error( '--output and --destination are required.' );
	}
	const destination = new URL( options.destination );
	if ( ! destination.pathname.endsWith( '/' ) ) {
		destination.pathname += '/';
	}

	return {
		output: path.resolve( options.output ),
		destination,
		expected: options.expected,
	};
}

/**
 * Creates a server that answers like a static host publishing the output under the destination's path.
 *
 * A directory is served by its `index.html`, a directory requested without a trailing slash is redirected to
 * the slash form, and anything else missing gets `404.html` with status 404. Paths outside the project path
 * belong to some other site, so they get a bare 404.
 *
 * @param {string} output   Output directory.
 * @param {string} basePath Destination path, with leading and trailing slash.
 * @return {http.Server} Server, not yet listening.
 */
function createHost( output, basePath ) {
	return http.createServer( ( request, response ) => {
		const requested = new URL( request.url, 'http://host' ).pathname;
		let relative;
		try {
			relative = decodeURIComponent( requested );
		} catch {
			relative = null;
		}
		if (
			relative === null ||
			! relative.startsWith( basePath ) ||
			relative.split( '/' ).includes( '..' )
		) {
			response.writeHead( 404 ).end( 'Not part of this site' );
			return;
		}
		const file = path.join( output, relative.slice( basePath.length ) );
		const stat = fs.existsSync( file ) ? fs.statSync( file ) : null;
		if ( stat?.isDirectory() && ! requested.endsWith( '/' ) ) {
			response.writeHead( 301, { Location: requested + '/' } ).end();
			return;
		}
		const served = stat?.isDirectory()
			? path.join( file, 'index.html' )
			: file;
		if ( fs.existsSync( served ) && fs.statSync( served ).isFile() ) {
			response.writeHead( 200, {
				'Content-Type':
					CONTENT_TYPES[ path.extname( served ) ] ??
					'application/octet-stream',
			} );
			response.end( fs.readFileSync( served ) );
			return;
		}
		const notFound = path.join( output, '404.html' );
		response.writeHead( 404, { 'Content-Type': CONTENT_TYPES[ '.html' ] } );
		response.end(
			fs.existsSync( notFound )
				? fs.readFileSync( notFound )
				: 'Not found'
		);
	} );
}

/**
 * Converts a route's output file to the URL path a visitor requests.
 *
 * @param {string} route Output-relative file, such as `blog/page/2/index.html`.
 * @return {string} Path below the destination, such as `blog/page/2/`.
 */
function routeToPath( route ) {
	if ( route === 'index.html' ) {
		return '';
	}

	return route.endsWith( '/index.html' )
		? route.slice( 0, -'index.html'.length )
		: route;
}

/**
 * Lists the same-site URLs a page asks a visitor's browser to fetch.
 *
 * @param {string} html Page markup.
 * @param {URL}    page The page's own URL, which relative references resolve against.
 * @return {URL[]} Absolute URLs, without fragments.
 */
function findLocalReferences( html, page ) {
	const references = [];
	for ( const match of html.matchAll(
		/<(a|link|script|img|source|video|audio)\b[^>]*>/gi
	) ) {
		const tag = match[ 0 ];
		const name = match[ 1 ].toLowerCase();
		const attribute = ( key ) =>
			tag
				.match(
					new RegExp(
						`\\s${ key }\\s*=\\s*(?:"([^"]*)"|'([^']*)')`,
						'i'
					)
				)
				?.slice( 1 )
				.find( ( value ) => value !== undefined );
		const target =
			name === 'a' || name === 'link'
				? attribute( 'href' )
				: attribute( 'src' );
		if (
			! target ||
			target.startsWith( '#' ) ||
			( name === 'link' &&
				! FOLLOWED_RELATIONS.test( attribute( 'rel' ) ?? '' ) )
		) {
			continue;
		}
		try {
			const url = new URL( target.replaceAll( '&amp;', '&' ), page );
			url.hash = '';
			if ( url.protocol === 'https:' || url.protocol === 'http:' ) {
				references.push( url );
			}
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
	const { output, destination, expected } = parseArguments(
		process.argv.slice( 2 )
	);
	const manifest = JSON.parse(
		fs.readFileSync(
			path.join( output, 'staticberg-manifest.json' ),
			'utf8'
		)
	);
	const problems = [];
	const server = createHost( output, destination.pathname );
	await new Promise( ( resolve ) =>
		server.listen( 0, '127.0.0.1', resolve )
	);
	const host = `http://127.0.0.1:${ server.address().port }`;

	// Requests go to the local host, but the destination's origin is what pages and feeds name.
	const get = async ( url ) => {
		const local = new URL( url.pathname + url.search, host );
		let response = await fetch( local, { redirect: 'manual' } );
		if ( response.status === 301 ) {
			response = await fetch(
				new URL( response.headers.get( 'location' ), host ),
				{ redirect: 'manual' }
			);
		}

		return response;
	};

	try {
		for ( const route of expected ) {
			if ( ! manifest.routes.includes( route ) ) {
				problems.push(
					`Expected route ${ route } is not in the manifest.`
				);
			}
		}

		const checked = new Set();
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
			for ( const reference of findLocalReferences( body, url ) ) {
				if (
					reference.origin !== destination.origin ||
					checked.has( reference.pathname )
				) {
					continue;
				}
				checked.add( reference.pathname );
				const linked = await get( reference );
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
		const notFoundPage = fs.readFileSync(
			path.join( output, '404.html' ),
			'utf8'
		);
		if (
			missing.status !== 404 ||
			( await missing.text() ) !== notFoundPage
		) {
			problems.push(
				'A missing path does not return the site 404.html with status 404.'
			);
		}

		console.log(
			`Checked ${ manifest.routes.length } routes and ${ checked.size } local links over HTTP at ${ destination.pathname }.`
		);
	} finally {
		server.close();
	}

	for ( const problem of problems ) {
		console.error( `Error: ${ problem }` );
	}

	return problems.length === 0 ? 0 : 1;
}

main().then(
	( status ) => process.exit( status ),
	( error ) => {
		console.error( `Error: ${ error.message }` );
		process.exit( 1 );
	}
);
