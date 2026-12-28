/**
 * Uploads a pull request's preview zips to a prerelease and comments the Playground links on it.
 *
 * Usage: node publish.mjs <directory with the zips>
 * Environment: GH_TOKEN, GITHUB_REPOSITORY, GITHUB_SERVER_URL, GITHUB_STEP_SUMMARY, PR_NUMBER, HEAD_SHA.
 *
 * It holds a token that can write, so it only handles the zips as files and never runs anything from them.
 *
 * @package
 */

import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import {
	MARKER,
	ZIPS,
	assetName,
	commentBody,
	playgroundLink,
	readVersions,
	staleAssets,
	staticBlueprint,
	wordpressBlueprint,
} from './blueprints.mjs';

// Release assets are the one place a repository can hand a browser a file without committing it.
const RELEASE = 'staticberg-previews';

const here = path.dirname( fileURLToPath( import.meta.url ) );
const [ input ] = process.argv.slice( 2 );
const {
	GITHUB_REPOSITORY: repository,
	GITHUB_SERVER_URL: server,
	GITHUB_STEP_SUMMARY: summary,
	PR_NUMBER: number,
	HEAD_SHA: sha,
} = process.env;
if (
	! input ||
	! repository ||
	! server ||
	! /^\d+$/.test( number ?? '' ) ||
	! /^[0-9a-f]{40}$/.test( sha ?? '' )
) {
	throw new Error(
		'This step publishes a pull request preview, so it runs in a workflow for the "pull_request" event.'
	);
}
const pullRequest = Number( number );

/**
 * Runs the GitHub CLI.
 *
 * @param {string[]} args    Arguments.
 * @param {Object}   options Extra options for execFileSync.
 * @return {string} What it printed.
 */
function gh( args, options = {} ) {
	return execFileSync( 'gh', args, {
		encoding: 'utf8',
		stdio: [ 'pipe', 'pipe', 'inherit' ],
		...options,
	} );
}

/**
 * Splits output into its non-empty lines.
 *
 * @param {string} text Output of a command.
 * @return {string[]} Lines.
 */
const lines = ( text ) => text.split( '\n' ).filter( Boolean );

/**
 * Tells whether the previews release is there.
 *
 * @return {boolean} False also when GitHub cannot be reached, in which case creating it fails and reports why.
 */
function releaseExists() {
	try {
		gh( [ 'release', 'view', RELEASE, '--repo', repository ], {
			stdio: [ 'pipe', 'pipe', 'ignore' ],
		} );
		return true;
	} catch {
		return false;
	}
}

if ( ! releaseExists() ) {
	try {
		gh( [
			'release',
			'create',
			RELEASE,
			'--repo',
			repository,
			'--prerelease',
			'--latest=false',
			'--title',
			'Staticberg previews',
			'--notes',
			'Files behind the preview links on open pull requests. Staticberg replaces and removes them; deleting this release breaks those links.',
		] );
	} catch ( error ) {
		// Another pull request's run may have created it in the meantime.
		if ( ! releaseExists() ) {
			throw error;
		}
	}
}

const staging = fs.mkdtempSync( path.join( os.tmpdir(), 'staticberg-assets-' ) );
const urls = {};
try {
	const files = ZIPS.map( ( zip ) => {
		const name = assetName( pullRequest, sha, zip );
		urls[ zip ] = `${ server }/${ repository }/releases/download/${ RELEASE }/${ name }`;
		const file = path.join( staging, name );
		fs.copyFileSync( path.join( input, `${ zip }.zip` ), file );
		return file;
	} );
	gh( [
		'release',
		'upload',
		RELEASE,
		...files,
		'--clobber',
		'--repo',
		repository,
	] );
} finally {
	fs.rmSync( staging, { recursive: true, force: true } );
}

const versions = readVersions(
	fs.readFileSync(
		path.join( here, '../build-environment/Dockerfile' ),
		'utf8'
	)
);
const body = commentBody( {
	sha,
	staticLink: playgroundLink(
		staticBlueprint( {
			site: urls.site,
			index: fs.readFileSync(
				path.join( here, 'static/index.php' ),
				'utf8'
			),
			php: versions.php,
		} )
	),
	wordpressLink: playgroundLink(
		wordpressBlueprint( { urls, ...versions } )
	),
} );
if ( summary ) {
	fs.appendFileSync( summary, body );
}

// One comment per pull request, updated on each push.
const [ existing ] = lines(
	gh( [
		'api',
		'--paginate',
		`repos/${ repository }/issues/${ pullRequest }/comments?per_page=100`,
		'--jq',
		`.[] | select(.user.type == "Bot" and (.body | startswith("${ MARKER }"))) | .id`,
	] )
);
gh(
	[
		'api',
		existing
			? `repos/${ repository }/issues/comments/${ existing }`
			: `repos/${ repository }/issues/${ pullRequest }/comments`,
		'--method',
		existing ? 'PATCH' : 'POST',
		'--silent',
		'--input',
		'-',
	],
	{ input: JSON.stringify( { body } ) }
);

// Only after the comment points at the new files. Leftovers cost space, not correctness, so this only warns.
try {
	const release = gh( [
		'api',
		`repos/${ repository }/releases/tags/${ RELEASE }`,
		'--jq',
		'.id',
	] ).trim();
	// Assets are listed before pull requests, so one published meanwhile cannot look closed.
	const assets = lines(
		gh( [
			'api',
			'--paginate',
			`repos/${ repository }/releases/${ release }/assets?per_page=100`,
			'--jq',
			'.[] | [.id, .name] | @tsv',
		] )
	).map( ( line ) => {
		const [ id, name ] = line.split( '\t' );
		return { id, name };
	} );
	const openPullRequests = lines(
		gh( [
			'api',
			'--paginate',
			`repos/${ repository }/pulls?state=open&per_page=100`,
			'--jq',
			'.[].number',
		] )
	).map( Number );
	for ( const asset of staleAssets( assets, {
		openPullRequests,
		pullRequest,
		sha,
	} ) ) {
		gh( [
			'api',
			'--method',
			'DELETE',
			`repos/${ repository }/releases/assets/${ asset.id }`,
		] );
	}
} catch ( error ) {
	console.log(
		`::warning::Old preview files were not removed: ${ error.message.split( '\n' )[ 0 ] }`
	);
}
