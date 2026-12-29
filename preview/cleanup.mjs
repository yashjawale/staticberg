/**
 * Removes a closed pull request's preview files and replaces the links in its comment.
 *
 * Usage: node cleanup.mjs
 * Environment: GH_TOKEN, GITHUB_REPOSITORY, PR_NUMBER.
 *
 * It holds a token that can write and reads nothing from the pull request. The pull request counts as closed because
 * the workflow says so, even if GitHub's list of open ones has not caught up.
 *
 * @package
 */

import { pullRequestAssets, removedCommentBody } from './blueprints.mjs';
import {
	deleteAsset,
	findComment,
	listAssets,
	writeComment,
} from './release.mjs';

const { GITHUB_REPOSITORY: repository, PR_NUMBER: number } = process.env;
if ( ! repository || ! /^\d+$/.test( number ?? '' ) ) {
	throw new Error(
		'This step removes a pull request preview, so it runs in a workflow for the "pull_request" event.'
	);
}
const pullRequest = Number( number );

const errors = [];
for ( const { id } of pullRequestAssets(
	listAssets( repository ),
	pullRequest
) ) {
	try {
		deleteAsset( repository, id );
	} catch ( error ) {
		// Keep going, so one failure does not leave the other files public.
		errors.push( error );
	}
}
// Another pull request's publishing run removes these files too, so only what is still there is a failure.
if ( errors.length ) {
	const left = pullRequestAssets( listAssets( repository ), pullRequest );
	if ( left.length ) {
		const names = left.map( ( { name } ) => name ).join( ', ' );
		throw new Error(
			`These preview files are still public. Run this job again or delete them by hand: ${ names }`,
			{ cause: errors[ 0 ] }
		);
	}
}

// Only after the files are gone. A pull request that never had a preview gets no comment.
const comment = findComment( repository, pullRequest );
if ( comment ) {
	writeComment( repository, pullRequest, comment, removedCommentBody() );
}
