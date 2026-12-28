/**
 * Tests of the pull request preview's blueprints, links, and cleanup.
 *
 * @package
 */

import fs from 'node:fs';
import path from 'node:path';
import { describe, expect, it } from 'vitest';
import {
	MARKER,
	PLACEHOLDER_URL,
	assetName,
	commentBody,
	playgroundLink,
	readVersions,
	rewriteAddress,
	staleAssets,
	staticBlueprint,
	wordpressBlueprint,
} from './blueprints.mjs';

/**
 * Reads a file of the repository; tests run from its root.
 *
 * @param {string} file Path from the root.
 * @return {string} Contents.
 */
const read = ( file ) => fs.readFileSync( path.resolve( file ), 'utf8' );
const sha = 'a'.repeat( 40 );

describe( 'rewriteAddress', () => {
	it( 'turns plain and JSON-escaped addresses into paths', () => {
		expect(
			rewriteAddress(
				'<a href="https://staticberg-preview.invalid/staticberg-preview/about/">'
			)
		).toBe( '<a href="/staticberg-preview/about/">' );
		expect(
			rewriteAddress(
				'"https:\\/\\/staticberg-preview.invalid\\/staticberg-preview"'
			)
		).toBe( '"\\/staticberg-preview"' );
	} );

	it( 'leaves other addresses alone', () => {
		const text = 'https://example.org/staticberg-preview/';
		expect( rewriteAddress( text ) ).toBe( text );
	} );
} );

describe( 'readVersions', () => {
	it( 'reads the versions the build environment pins', () => {
		const versions = readVersions( read( 'build-environment/Dockerfile' ) );
		expect( versions.php ).toMatch( /^\d+\.\d+$/ );
		expect( versions.wp ).toMatch( /^\d+\.\d+$/ );
	} );

	it( 'fails when the Dockerfile no longer names them', () => {
		expect( () => readVersions( 'FROM alpine' ) ).toThrow( 'versions' );
	} );
} );

it( 'builds the site for the address the packing step rewrites', () => {
	expect( read( 'preview/action.yml' ) ).toContain( PLACEHOLDER_URL );
} );

describe( 'blueprints', () => {
	const urls = {
		site: 'https://github.com/o/r/releases/download/t/site.zip',
		source: 'https://github.com/o/r/releases/download/t/source.zip',
		plugin: 'https://github.com/o/r/releases/download/t/plugin.zip',
		helpers: 'https://github.com/o/r/releases/download/t/helpers.zip',
	};
	const fixed = staticBlueprint( {
		site: urls.site,
		index: read( 'preview/static/index.php' ),
		php: '8.4',
	} );
	const wordpress = wordpressBlueprint( { urls, php: '8.4', wp: '7.2' } );

	it( 'runs no WordPress for the static site', () => {
		expect( fixed.preferredVersions.wp ).toBe( false );
	} );

	it( 'installs the theme in a request before the import', () => {
		const code = wordpress.steps
			.filter( ( step ) => step.step === 'runPHP' )
			.map( ( step ) => step.code );
		expect( code[ 0 ] ).toContain( "'theme'" );
		expect( code[ 1 ] ).toContain( "'import'" );
	} );

	it.each( [
		[ 'static', fixed ],
		[ 'WordPress', wordpress ],
	] )( 'encodes the %s blueprint into a link', ( name, blueprint ) => {
		const link = playgroundLink( blueprint );
		const fragment = link.split( '#' )[ 1 ];
		// Nothing that would end a Markdown link or need escaping.
		expect( fragment ).toMatch( /^[A-Za-z0-9+/]+=*$/ );
		const json = Buffer.from( fragment, 'base64' ).toString( 'utf8' );
		// Playground decodes byte by byte, so only ASCII survives.
		expect( json ).toMatch( /^[\x20-\x7e]*$/ );
		expect( JSON.parse( json ) ).toEqual( blueprint );
	} );
} );

describe( 'staleAssets', () => {
	/**
	 * Makes an asset as the previews release lists it.
	 *
	 * @param {number} pullRequest Pull request number.
	 * @param {string} commit      Head commit.
	 * @return {{id: string, name: string}} Asset.
	 */
	const asset = ( pullRequest, commit ) => ( {
		id: `${ pullRequest }-${ commit[ 0 ] }`,
		name: assetName( pullRequest, commit, 'site' ),
	} );
	const older = 'b'.repeat( 40 );

	it( 'picks closed pull requests and earlier commits of this one', () => {
		const assets = [
			asset( 1, sha ),
			asset( 1, older ),
			asset( 2, older ),
			asset( 3, older ),
			{ id: 'x', name: 'unrelated.zip' },
		];
		expect(
			staleAssets( assets, {
				openPullRequests: [ 2 ],
				pullRequest: 1,
				sha,
			} ).map( ( { id } ) => id )
		).toEqual( [ '1-b', '3-b' ] );
	} );
} );

it( 'marks the comment so the next push can update it', () => {
	const body = commentBody( {
		sha,
		staticLink: 'https://example.org/#a',
		wordpressLink: 'https://example.org/#b',
	} );
	expect( body.startsWith( MARKER ) ).toBe( true );
	// Each badge is an image with text for those who cannot see it, linked to its preview.
	expect( body ).toMatch(
		/\[!\[Preview the static site\]\(https:[^)]+\)\]\(https:\/\/example\.org\/#a\)/
	);
	expect( body ).toMatch(
		/\[!\[Open it in WordPress\]\(https:[^)]+\)\]\(https:\/\/example\.org\/#b\)/
	);
	expect( body ).toContain( 'aaaaaaa' );
} );
