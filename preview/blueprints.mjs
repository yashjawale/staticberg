/**
 * The parts of the pull request preview that need no network or filesystem, shared by pack.mjs, publish.mjs, and
 * cleanup.mjs.
 *
 * @package
 */

// A preview's address is not known until a browser opens it, so the site is built for this address and pack.mjs
// turns it into a path. action.yml passes the same address to the build.
export const PLACEHOLDER_URL =
	'https://staticberg-preview.invalid/staticberg-preview/';

// The directory the static site is served from inside Playground.
export const SITE_PATH = '/staticberg-preview';

// The zips pack.mjs writes and publish.mjs uploads.
export const ZIPS = [ 'site', 'source', 'plugin', 'helpers' ];

// Finds the comment to update on the next push.
export const MARKER = '<!-- staticberg-preview -->';

// The comment's buttons. GitHub fetches them through its own image proxy, so readers never contact shields.io.
const BADGES = 'https://img.shields.io/badge/';
const STATIC_BADGE = `${ BADGES }Preview_built_site-2ea44f?style=for-the-badge`;
const WORDPRESS_BADGE = `${ BADGES }Open_in_WordPress-3858e9?style=for-the-badge&logo=wordpress&logoColor=white`;

/**
 * Turns every address of the placeholder site into a path on the same host.
 *
 * @param {string} text Contents of a built file.
 * @return {string} The contents, with plain and JSON-escaped addresses rewritten.
 */
export function rewriteAddress( text ) {
	const address = PLACEHOLDER_URL.replace( /\/$/, '' );
	return text
		.replaceAll( address, SITE_PATH )
		.replaceAll(
			address.replaceAll( '/', '\\/' ),
			SITE_PATH.replaceAll( '/', '\\/' )
		);
}

/**
 * Reads the versions the build environment pins, so a preview runs the ones the site was built with.
 *
 * @param {string} dockerfile Contents of build-environment/Dockerfile.
 * @return {{php: string, wp: string}} PHP and WordPress versions, each as "major.minor".
 */
export function readVersions( dockerfile ) {
	const php = /^FROM php:(\d+\.\d+)/m.exec( dockerfile )?.[ 1 ];
	const wp = /^ARG WORDPRESS_VERSION=(\d+\.\d+)/m.exec( dockerfile )?.[ 1 ];
	if ( ! php || ! wp ) {
		throw new Error(
			'The PHP and WordPress versions were not found in build-environment/Dockerfile.'
		);
	}
	return { php, wp };
}

/**
 * Describes a resource Playground downloads.
 *
 * @param {string} url Address of the file.
 * @return {Object} Blueprint resource.
 */
const remote = ( url ) => ( { resource: 'url', url } );

/**
 * Serves the built site in a Playground that runs no WordPress.
 *
 * @param {Object} options       What to load.
 * @param {string} options.site  Address of the site zip.
 * @param {string} options.index Contents of static/index.php.
 * @param {string} options.php   PHP version.
 * @return {Object} Blueprint.
 */
export function staticBlueprint( { site, index, php } ) {
	return {
		preferredVersions: { php, wp: false },
		landingPage: `${ SITE_PATH }/`,
		steps: [
			{ step: 'mkdir', path: `/wordpress${ SITE_PATH }` },
			{
				step: 'unzip',
				zipFile: remote( site ),
				extractToPath: `/wordpress${ SITE_PATH }`,
			},
			// Again at the top, because Playground looks for any path containing wp-content or wp-includes there.
			{
				step: 'unzip',
				zipFile: remote( site ),
				extractToPath: '/wordpress',
			},
			{ step: 'writeFile', path: '/wordpress/index.php', data: index },
		],
	};
}

/**
 * Installs the plugin in a new WordPress and imports the pull request's source into it.
 *
 * @param {Object} options      What to load.
 * @param {Object} options.urls Addresses of the plugin, helpers, and source zips.
 * @param {string} options.php  PHP version.
 * @param {string} options.wp   WordPress version.
 * @return {Object} Blueprint.
 */
export function wordpressBlueprint( { urls, php, wp } ) {
	const source = '/tmp/staticberg-source';
	/**
	 * Runs one step of the import. Each gets its own request, because a theme's code is only loaded by the request
	 * after the one that activates it.
	 *
	 * @param {string} step "theme" or "import".
	 * @return {Object} Blueprint step.
	 */
	const run = ( step ) => ( {
		step: 'runPHP',
		code: `<?php require '/wordpress/wp-load.php'; staticberg_preview_run( '${ step }', '${ source }' );`,
	} );
	return {
		preferredVersions: { php, wp },
		// The declared theme is downloaded from WordPress.org or GitHub.
		features: { networking: true },
		landingPage: '/wp-admin/admin.php?page=staticberg-export',
		login: true,
		steps: [
			{
				step: 'installPlugin',
				pluginData: remote( urls.plugin ),
				options: { activate: true, targetFolderName: 'staticberg' },
			},
			{
				step: 'unzip',
				zipFile: remote( urls.helpers ),
				extractToPath: '/wordpress/wp-content/mu-plugins',
			},
			{ step: 'mkdir', path: source },
			{
				step: 'unzip',
				zipFile: remote( urls.source ),
				extractToPath: source,
			},
			run( 'theme' ),
			run( 'import' ),
		],
	};
}

/**
 * Makes a link that opens Playground with a blueprint.
 *
 * @param {Object} blueprint Blueprint, which must be plain ASCII: Playground decodes it byte by byte.
 * @return {string} Address. Base64 keeps brackets and spaces out of it, which would break a Markdown link.
 */
export function playgroundLink( blueprint ) {
	const encoded = Buffer.from( JSON.stringify( blueprint ) ).toString(
		'base64'
	);
	return `https://playground.wordpress.net/#${ encoded }`;
}

/**
 * Names a release asset so later runs can tell which pull request and commit it belongs to.
 *
 * @param {number} pullRequest Pull request number.
 * @param {string} sha         Head commit.
 * @param {string} zip         One of ZIPS.
 * @return {string} File name.
 */
export function assetName( pullRequest, sha, zip ) {
	return `pr-${ pullRequest }-${ sha }-${ zip }.zip`;
}

/**
 * Picks the release assets no preview needs any more.
 *
 * @param {Array<{id: string, name: string}>} assets                   Assets of the previews release.
 * @param {Object}                            current                  What is still wanted.
 * @param {number[]}                          current.openPullRequests Numbers of the open pull requests.
 * @param {number}                            current.pullRequest      Pull request just published.
 * @param {string}                            current.sha              Its head commit.
 * @return {Array<{id: string, name: string}>} Assets of closed pull requests and of this one's earlier commits.
 */
export function staleAssets(
	assets,
	{ openPullRequests, pullRequest, sha }
) {
	return assets.filter( ( { name } ) => {
		const match = /^pr-(\d+)-([0-9a-f]+)-[a-z]+\.zip$/.exec( name );
		if ( ! match ) {
			return false;
		}
		const number = Number( match[ 1 ] );
		return number === pullRequest
			? match[ 2 ] !== sha
			: ! openPullRequests.includes( number );
	} );
}

/**
 * Picks every release asset of one pull request, whichever commit it was built for.
 *
 * @param {Array<{id: string, name: string}>} assets      Assets of the previews release.
 * @param {number}                            pullRequest Pull request number.
 * @return {Array<{id: string, name: string}>} Its assets.
 */
export function pullRequestAssets( assets, pullRequest ) {
	const name = new RegExp( `^pr-${ pullRequest }-[0-9a-f]+-[a-z]+\\.zip$` );
	return assets.filter( ( asset ) => name.test( asset.name ) );
}

/**
 * Writes the comment that replaces the links of a closed pull request. It keeps MARKER, so reopening updates it.
 *
 * @return {string} Markdown, starting with MARKER.
 */
export function removedCommentBody() {
	return `${ MARKER }
### Staticberg preview

The preview files were removed because this pull request is closed. Reopen it to publish them again.
`;
}

/**
 * Writes the pull request comment. It is English only, as GitHub comments have no WordPress translations.
 *
 * @param {Object} preview               Links to show.
 * @param {string} preview.sha           Head commit the preview was built for.
 * @param {string} preview.staticLink    Playground link to the built site.
 * @param {string} preview.wordpressLink Playground link to WordPress with the source imported.
 * @return {string} Markdown, starting with MARKER.
 */
export function commentBody( { sha, staticLink, wordpressLink } ) {
	return `${ MARKER }
### Staticberg preview

Built for commit \`${ sha.slice( 0, 7 ) }\`.

[![Preview built site](${ STATIC_BADGE })](${ staticLink }) [![Open in WordPress](${ WORDPRESS_BADGE })](${ wordpressLink })

- **Built site:** the pages as they would be published.
- **WordPress:** this source imported into a new WordPress site to test dashboard & editor features.

Both run in [WordPress Playground](https://wordpress.org/playground/), inside your browser, and take a moment to start. Both include the plugins the source declares. Nothing you change there is saved to the repository.
`;
}
