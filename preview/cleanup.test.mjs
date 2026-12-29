/**
 * Tests of removing preview files, on closing and after publishing, with GitHub faked.
 *
 * @package
 */

import { beforeEach, describe, expect, it, vi } from 'vitest';
import { MARKER } from './blueprints.mjs';
import { removeStalePreviews } from './remove.mjs';

const github = vi.hoisted( () => ( {
	listAssets: vi.fn(),
	listOpenPullRequests: vi.fn(),
	deleteAsset: vi.fn(),
	findComment: vi.fn(),
	writeComment: vi.fn(),
} ) );
vi.mock( './release.mjs', () => github );

const sha = 'a'.repeat( 40 );
const mine = { id: '1', name: `pr-1-${ sha }-site.zip` };
const older = { id: '2', name: `pr-1-${ 'b'.repeat( 40 ) }-source.zip` };
// Pull request 12 starts with the same digit and must be left alone.
const others = [
	{ id: '3', name: `pr-12-${ sha }-site.zip` },
	{ id: '4', name: 'unrelated.zip' },
];

/**
 * Runs the script, which does its work when imported.
 *
 * @return {Promise<Object>} Resolves once it has finished.
 */
function cleanUp() {
	vi.resetModules();
	return import( './cleanup.mjs' );
}

beforeEach( () => {
	vi.resetAllMocks();
	vi.stubEnv( 'GITHUB_REPOSITORY', 'o/r' );
	vi.stubEnv( 'PR_NUMBER', '1' );
	github.listAssets.mockReturnValue( [ mine, older, ...others ] );
	github.findComment.mockReturnValue( '99' );
} );

describe( 'cleanup', () => {
	it( 'deletes only this pull request’s files and rewrites its comment', async () => {
		await cleanUp();

		expect( github.deleteAsset.mock.calls ).toEqual( [
			[ 'o/r', '1' ],
			[ 'o/r', '2' ],
		] );
		const [ , pullRequest, comment, body ] =
			github.writeComment.mock.calls[ 0 ];
		expect( [ pullRequest, comment ] ).toEqual( [ 1, '99' ] );
		expect( body.startsWith( MARKER ) ).toBe( true );
		expect( body ).not.toContain( 'playground' );
	} );

	it( 'adds no comment to a pull request that never had a preview', async () => {
		github.listAssets.mockReturnValue( others );
		github.findComment.mockReturnValue( undefined );

		await cleanUp();

		expect( github.deleteAsset ).not.toHaveBeenCalled();
		expect( github.writeComment ).not.toHaveBeenCalled();
	} );

	it( 'fails and leaves the comment while a file is still public', async () => {
		github.deleteAsset.mockImplementationOnce( () => {
			throw new Error( 'refused' );
		} );

		await expect( cleanUp() ).rejects.toThrow( mine.name );
		// The other file is still tried.
		expect( github.deleteAsset ).toHaveBeenCalledTimes( 2 );
		expect( github.writeComment ).not.toHaveBeenCalled();
	} );

	it( 'accepts a file another run deleted first', async () => {
		github.deleteAsset.mockImplementation( () => {
			throw new Error( 'not found' );
		} );
		github.listAssets
			.mockReturnValueOnce( [ mine, ...others ] )
			.mockReturnValueOnce( others );

		await cleanUp();

		expect( github.writeComment ).toHaveBeenCalled();
	} );

	it( 'refuses to run without a pull request', async () => {
		vi.stubEnv( 'PR_NUMBER', '' );

		await expect( cleanUp() ).rejects.toThrow( 'pull_request' );
		expect( github.listAssets ).not.toHaveBeenCalled();
	} );
} );

describe( 'removeStalePreviews', () => {
	const published = 'c'.repeat( 40 );
	const current = { id: '5', name: `pr-2-${ published }-site.zip` };
	const earlier = { id: '6', name: `pr-2-${ sha }-site.zip` };
	const open = { id: '7', name: `pr-3-${ sha }-site.zip` };

	beforeEach( () => {
		github.listAssets.mockReturnValue( [
			mine,
			current,
			earlier,
			open,
			...others,
		] );
		github.listOpenPullRequests.mockReturnValue( [ 2, 3 ] );
	} );

	it( 'removes what is left over and rewrites only closed pull requests’ comments', () => {
		removeStalePreviews( 'o/r', 2, published );

		expect(
			github.deleteAsset.mock.calls.map( ( [ , id ] ) => id )
		).toEqual( [ '1', '6', '3' ] );
		expect(
			github.writeComment.mock.calls.map( ( [ , number ] ) => number )
		).toEqual( [ 1, 12 ] );
	} );

	it( 'warns about a file it cannot remove and carries on', () => {
		const log = vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		github.deleteAsset.mockImplementationOnce( () => {
			throw new Error( 'refused' );
		} );

		removeStalePreviews( 'o/r', 2, published );

		expect( log ).toHaveBeenCalledWith(
			expect.stringContaining( '::warning::' )
		);
		// Pull request 1 keeps its comment, as its file is still public.
		expect(
			github.writeComment.mock.calls.map( ( [ , number ] ) => number )
		).toEqual( [ 12 ] );
		log.mockRestore();
	} );

	it( 'only warns when GitHub cannot be asked', () => {
		const log = vi.spyOn( console, 'log' ).mockImplementation( () => {} );
		github.listAssets.mockImplementation( () => {
			throw new Error( 'unreachable' );
		} );

		expect( () =>
			removeStalePreviews( 'o/r', 2, published )
		).not.toThrow();
		expect( github.deleteAsset ).not.toHaveBeenCalled();
		log.mockRestore();
	} );
} );
