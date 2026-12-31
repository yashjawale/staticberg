/**
 * Adds a copy button to code blocks that name a language.
 *
 * The button is added here rather than in the page, so that it is absent where it could not work and its
 * label stays out of the search index.
 */

/**
 * The paths of the `copy`, `check`, and `closeSmall` icons of `@wordpress/icons`. They are written out here
 * because this script is published as it is, without a build step or WordPress's packages.
 *
 * The tick and the cross fill little of their 24-unit box. A tighter view box shows them as large as the copy
 * icon, and their thinner stroke keeps the lines the same weight.
 */
const ICONS = {
	copy: {
		viewBox: '0 0 24 24',
		width: 1.5,
		paths: [
			'M20.25 6.75V19C20.25 19.6904 19.6904 20.25 19 20.25H6.75',
			'M3.75 5C3.75 4.30964 4.30964 3.75 5 3.75H16C16.6904 3.75 17.25 4.30964 17.25 5V16C17.25 16.6904 16.6904 17.25 16 17.25H5C4.30964 17.25 3.75 16.6904 3.75 16V5Z',
		],
	},
	check: {
		viewBox: '4.5 4 15 15',
		width: 0.94,
		paths: [ 'M7 12L10 15L17 8' ],
	},
	failed: {
		viewBox: '4.5 4.5 15 15',
		width: 0.94,
		paths: [ 'M7.75 16.25L16.25 7.75M16.25 16.25L7.75 7.75' ],
	},
};

/**
 * Draws one icon.
 *
 * @param {keyof typeof ICONS} name Icon to draw.
 * @return {SVGSVGElement} The icon, hidden from screen readers.
 */
function createIcon( name ) {
	const namespace = 'http://www.w3.org/2000/svg';
	const icon = document.createElementNS( namespace, 'svg' );
	for ( const [ attribute, value ] of Object.entries( {
		class: `staticberg-code__icon staticberg-code__icon--${ name }`,
		viewBox: ICONS[ name ].viewBox,
		fill: 'none',
		stroke: 'currentColor',
		'stroke-width': String( ICONS[ name ].width ),
		'aria-hidden': 'true',
		focusable: 'false',
	} ) ) {
		icon.setAttribute( attribute, value );
	}
	for ( const shape of ICONS[ name ].paths ) {
		const path = document.createElementNS( namespace, 'path' );
		path.setAttribute( 'd', shape );
		// Lets the styles draw the tick without knowing its length.
		path.setAttribute( 'pathLength', '1' );
		icon.append( path );
	}
	return icon;
}

/**
 * Adds the button to one code block.
 *
 * @param {HTMLElement} block The `pre` element, whose data attributes hold the translated labels.
 */
function addCopyButton( block ) {
	const code = block.querySelector( 'code' );
	// An empty block has nothing to copy.
	if ( ! code?.textContent?.trim() ) {
		return;
	}

	const button = document.createElement( 'button' );
	button.type = 'button';
	button.className = 'staticberg-code__copy';
	button.title = block.dataset.copy ?? '';
	button.setAttribute( 'aria-label', button.title );
	button.append(
		createIcon( 'copy' ),
		createIcon( 'check' ),
		createIcon( 'failed' )
	);

	// The button shows the result only as an icon, so it is also said here.
	const status = document.createElement( 'span' );
	status.className = 'staticberg-code__status';
	status.setAttribute( 'role', 'status' );

	let reset = 0;
	button.addEventListener( 'click', async () => {
		// Emptied first, so that the same result is announced again.
		status.textContent = '';
		let state = 'is-copied';
		let label = block.dataset.copied;
		try {
			// Without the final newline, a pasted command does not run by itself.
			await navigator.clipboard.writeText( ( code.textContent ?? '' ).replace( /\n$/, '' ) );
		} catch {
			state = 'is-failed';
			label = block.dataset.copyFailed;
		}
		button.classList.remove( 'is-copied', 'is-failed' );
		button.classList.add( state );
		button.title = status.textContent = label ?? '';
		window.clearTimeout( reset );
		reset = window.setTimeout( () => {
			button.classList.remove( state );
			button.title = block.dataset.copy ?? '';
		}, 2000 );
	} );

	block.classList.add( 'has-copy-button' );
	block.prepend( button, status );
}

// Browsers offer the clipboard only over HTTPS and on localhost.
if ( navigator.clipboard ) {
	for ( const block of document.querySelectorAll( 'pre.staticberg-code' ) ) {
		addCopyButton( /** @type {HTMLElement} */ ( block ) );
	}
}
