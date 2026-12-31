/**
 * Adds a copy button to code blocks that name a language.
 *
 * The button is added here rather than in the page, so that it is absent where it could not work and its
 * label stays out of the search index.
 */

/**
 * The icons of the button's states, as SVG markup. They are WordPress's own, from the files in `icons/`, which
 * PHP passes on because this script is published as it is, without a build step or WordPress's packages.
 *
 * @type {{ copy: string, check: string, failed: string }}
 */
const ICONS = window.staticbergCodeIcons;

/**
 * The tick and the cross fill little of their 24-unit box. A tighter view box shows them as large as the copy
 * icon, and the styles thin their lines to keep the weight the same.
 */
const VIEW_BOXES = { check: '4.5 4 15 15', failed: '4.5 4.5 15 15' };

/**
 * Draws one icon.
 *
 * @param {keyof typeof ICONS} name Icon to draw.
 * @return {Element} The icon, hidden from screen readers.
 */
function createIcon( name ) {
	const template = document.createElement( 'template' );
	template.innerHTML = ICONS[ name ].trim();
	const icon = /** @type {Element} */ ( template.content.firstElementChild );
	icon.setAttribute( 'class', `staticberg-code__icon staticberg-code__icon--${ name }` );
	icon.setAttribute( 'aria-hidden', 'true' );
	icon.setAttribute( 'focusable', 'false' );
	if ( name in VIEW_BOXES ) {
		icon.setAttribute( 'viewBox', VIEW_BOXES[ name ] );
	}
	for ( const path of icon.querySelectorAll( 'path' ) ) {
		// Lets the styles draw the tick without knowing its length, which a line that does not scale would undo.
		path.removeAttribute( 'vector-effect' );
		path.setAttribute( 'pathLength', '1' );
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
