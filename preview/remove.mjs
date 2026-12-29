/**
 * Removes preview files no pull request needs: all of a closed one's, and those of earlier commits.
 *
 * Shared by cleanup.mjs, which runs when a pull request closes, and publish.mjs, which catches what that missed.
 *
 * @package
 */

import {
	pullRequestAssets,
	removedCommentBody,
	staleAssets,
} from './blueprints.mjs';
import {
	deleteAsset,
	findComment,
	listAssets,
	listOpenPullRequests,
	writeComment,
} from './release.mjs';

/**
 * Removes a closed pull request's files, then says so in its comment.
 *
 * @param {string}                            repository  "owner/name".
 * @param {number}                            pullRequest Pull request number.
 * @param {Array<{id: string, name: string}>} assets      Assets of the previews release.
 * @throws {Error} When a file is still public, in which case the comment is left as it was.
 */
export function removePreview( repository, pullRequest, assets ) {
	const errors = [];
	for ( const { id } of pullRequestAssets( assets, pullRequest ) ) {
		try {
			deleteAsset( repository, id );
		} catch ( error ) {
			// Keep going, so one failure does not leave the other files public.
			errors.push( error );
		}
	}
	// Another run may have removed the same files first, so only what is still there is a failure.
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

	// A pull request that never had a preview gets no comment.
	const comment = findComment( repository, pullRequest );
	if ( comment ) {
		writeComment( repository, pullRequest, comment, removedCommentBody() );
	}
}

/**
 * Removes what a new preview leaves behind: this pull request's earlier files, and those of closed pull requests whose
 * cleanup did not run. Leftovers do not break the new preview, so failures only warn.
 *
 * @param {string} repository  "owner/name".
 * @param {number} pullRequest Pull request just published.
 * @param {string} sha         Its head commit.
 */
export function removeStalePreviews( repository, pullRequest, sha ) {
	/**
	 * Reports a failure as an annotation on the run.
	 *
	 * @param {Error} error What failed.
	 */
	const warn = ( error ) =>
		console.log(
			`::warning::Old preview files were not removed: ${ error.message.split( '\n' )[ 0 ] }`
		);
	try {
		// Assets are listed before pull requests, so one published meanwhile cannot look closed.
		const assets = listAssets( repository );
		const stale = staleAssets( assets, {
			openPullRequests: listOpenPullRequests( repository ),
			pullRequest,
			sha,
		} );
		// One pull request at a time, so a failure keeps neither the others' files nor their comments.
		const numbers = new Set(
			stale.map( ( { name } ) => Number( name.split( '-' )[ 1 ] ) )
		);
		for ( const number of numbers ) {
			try {
				if ( number === pullRequest ) {
					// Its comment already points at the new files.
					for ( const { id } of pullRequestAssets( stale, number ) ) {
						deleteAsset( repository, id );
					}
				} else {
					removePreview( repository, number, assets );
				}
			} catch ( error ) {
				warn( error );
			}
		}
	} catch ( error ) {
		warn( error );
	}
}
