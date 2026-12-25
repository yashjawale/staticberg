/**
 * Puts text on the clipboard, also where the Clipboard API is refused.
 */

/**
 * Copies text.
 *
 * The API is refused in a frame that was not given its permission, as in WordPress Playground, and is missing
 * on a plain HTTP address. The older copy command works in both. WordPress's `useCopyToClipboard` does not
 * turn to it when the API refuses, and reports nothing.
 *
 * @param text Text to copy.
 * @return Whether it was copied.
 */
export async function copyText( text: string ): Promise< boolean > {
	try {
		await navigator.clipboard.writeText( text );

		return true;
	} catch {
		return copyBySelection( text );
	}
}

/**
 * Copies by selecting the text in a field made for the purpose.
 *
 * @param text Text to copy.
 * @return Whether the browser accepted the command.
 */
function copyBySelection( text: string ): boolean {
	const { activeElement, body } = document;
	const field = document.createElement( 'textarea' );
	field.value = text;
	field.setAttribute( 'readonly', '' );
	field.style.position = 'fixed';
	field.style.left = '-9999px';
	body.appendChild( field );
	field.select();
	try {
		return document.execCommand( 'copy' );
	} catch {
		return false;
	} finally {
		field.remove();
		// Selecting moved focus off the button that was pressed.
		( activeElement as HTMLElement | null )?.focus();
	}
}
