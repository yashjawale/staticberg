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

import { removePreview } from './remove.mjs';
import { listAssets } from './release.mjs';

const { GITHUB_REPOSITORY: repository, PR_NUMBER: number } = process.env;
if ( ! repository || ! /^\d+$/.test( number ?? '' ) ) {
	throw new Error(
		'This step removes a pull request preview, so it runs in a workflow for the "pull_request" event.'
	);
}

// A failure here fails the run.
removePreview( repository, Number( number ), listAssets( repository ) );
