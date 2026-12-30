/**
 * Adds a copy button to code blocks that name a language.
 *
 * The button is added here rather than in the page, so that it is absent where it could not work and its
 * label stays out of the search index.
 */

/**
 * Adds the button to one code block.
 *
 * @param {HTMLElement} block The `pre` element, whose data attributes hold the translated labels.
 */
function addCopyButton( block ) {
	const code = block.querySelector( 'code' );
	if ( ! code ) {
		return;
	}

	const button = document.createElement( 'button' );
	button.type = 'button';
	button.className = 'staticberg-code__copy';
	button.textContent = block.dataset.copy ?? '';
	button.setAttribute( 'aria-live', 'polite' );

	let reset = 0;
	button.addEventListener( 'click', async () => {
		let label = block.dataset.copied;
		try {
			// Without the final newline, a pasted command does not run by itself.
			await navigator.clipboard.writeText( ( code.textContent ?? '' ).replace( /\n$/, '' ) );
		} catch {
			label = block.dataset.copyFailed;
		}
		button.textContent = label ?? '';
		window.clearTimeout( reset );
		reset = window.setTimeout( () => {
			button.textContent = block.dataset.copy ?? '';
		}, 2000 );
	} );

	block.classList.add( 'has-copy-button' );
	block.prepend( button );
}

// Browsers offer the clipboard only over HTTPS and on localhost.
if ( navigator.clipboard ) {
	for ( const block of document.querySelectorAll( 'pre.staticberg-code' ) ) {
		addCopyButton( /** @type {HTMLElement} */ ( block ) );
	}
}
