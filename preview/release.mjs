/**
 * The GitHub calls on the previews release and pull requests, shared by the publishing and cleanup scripts.
 *
 * Environment: GH_TOKEN, which the GitHub CLI reads.
 *
 * @package
 */

import { execFileSync } from 'node:child_process';
import { MARKER } from './blueprints.mjs';

// Release assets are the one place a repository can hand a browser a file without committing it.
export const RELEASE = 'staticberg-previews';

/**
 * Runs the GitHub CLI.
 *
 * @param {string[]} args    Arguments.
 * @param {Object}   options Extra options for execFileSync.
 * @return {string} What it printed.
 * @throws {Error} When it exits with a failure.
 */
export function gh( args, options = {} ) {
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
export const lines = ( text ) => text.split( '\n' ).filter( Boolean );

/**
 * Lists the files of the previews release.
 *
 * @param {string} repository "owner/name".
 * @return {Array<{id: string, name: string}>} Assets, none when there is no such release.
 * @throws {Error} When GitHub cannot be asked, so that it never looks like there is nothing to remove.
 */
export function listAssets( repository ) {
	// Searched in the full list, because asking for the tag fails the same way for "not there" and "unreachable".
	const [ release ] = lines(
		gh( [
			'api',
			'--paginate',
			`repos/${ repository }/releases?per_page=100`,
			'--jq',
			`.[] | select(.tag_name == "${ RELEASE }") | .id`,
		] )
	);
	if ( ! release ) {
		return [];
	}
	return lines(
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
}

/**
 * Lists the pull requests that are still open.
 *
 * @param {string} repository "owner/name".
 * @return {number[]} Their numbers.
 * @throws {Error} When GitHub cannot be asked.
 */
export function listOpenPullRequests( repository ) {
	return lines(
		gh( [
			'api',
			'--paginate',
			`repos/${ repository }/pulls?state=open&per_page=100`,
			'--jq',
			'.[].number',
		] )
	).map( Number );
}

/**
 * Deletes a file of a release.
 *
 * @param {string} repository "owner/name".
 * @param {string} id         Asset ID.
 * @throws {Error} When it was not deleted.
 */
export function deleteAsset( repository, id ) {
	gh( [
		'api',
		'--method',
		'DELETE',
		`repos/${ repository }/releases/assets/${ id }`,
	] );
}

/**
 * Finds the preview comment of a pull request.
 *
 * @param {string} repository  "owner/name".
 * @param {number} pullRequest Pull request number.
 * @return {string|undefined} Comment ID, or undefined when there is none yet.
 */
export function findComment( repository, pullRequest ) {
	const [ comment ] = lines(
		gh( [
			'api',
			'--paginate',
			`repos/${ repository }/issues/${ pullRequest }/comments?per_page=100`,
			'--jq',
			`.[] | select(.user.type == "Bot" and (.body | startswith("${ MARKER }"))) | .id`,
		] )
	);
	return comment;
}

/**
 * Updates the preview comment, or adds it to the pull request.
 *
 * @param {string}           repository  "owner/name".
 * @param {number}           pullRequest Pull request number.
 * @param {string|undefined} comment     ID from findComment().
 * @param {string}           body        Markdown.
 */
export function writeComment( repository, pullRequest, comment, body ) {
	gh(
		[
			'api',
			comment
				? `repos/${ repository }/issues/comments/${ comment }`
				: `repos/${ repository }/issues/${ pullRequest }/comments`,
			'--method',
			comment ? 'PATCH' : 'POST',
			'--silent',
			'--input',
			'-',
		],
		{ input: JSON.stringify( { body } ) }
	);
}
