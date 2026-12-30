/**
 * Checks and describes the address a site is published at.
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Says what keeps a string from being the site's public address.
 *
 * The rules are those of `UrlParser::is_destination()`, so that what the field accepts the server does too.
 *
 * @param value Entered address, without surrounding spaces.
 * @return What to change, or an empty string for a usable address.
 */
export function destinationProblem( value: string ): string {
	if ( /[ \t\n\r\f\v"'<>\\]/.test( value ) ) {
		return __(
			'Remove the spaces, quotation marks, angle brackets, or backslashes from the address.',
			'staticberg'
		);
	}
	if ( ! /^https?:\/\//i.test( value ) ) {
		return __(
			'Enter an address that starts with https:// or http://.',
			'staticberg'
		);
	}
	try {
		new URL( value );
	} catch {
		return __(
			'Enter a complete address, such as https://example.com/.',
			'staticberg'
		);
	}
	// Read from the text, because URL() drops an empty user name, query, or fragment, which the server refuses.
	if ( /^https?:\/\/[^/?#]*@/i.test( value ) ) {
		return __(
			'Remove the user name and password from the address.',
			'staticberg'
		);
	}
	if ( value.includes( '?' ) ) {
		return __(
			'Remove the "?" and everything after it from the address.',
			'staticberg'
		);
	}
	if ( value.includes( '#' ) ) {
		return __(
			'Remove the "#" and everything after it from the address.',
			'staticberg'
		);
	}

	return '';
}

/**
 * Says what an address means for the links of the built site.
 *
 * @param value Entered address.
 * @return Explanation.
 */
export function describePath( value: string ): string {
	if ( destinationProblem( value.trim() ) ) {
		return __(
			'The public address, including the folder if the site is not at the top of its domain.',
			'staticberg'
		);
	}
	const path = new URL( value.trim() ).pathname.replace( /\/?$/, '/' );

	return path === '/'
		? __( 'The site will sit at the top of its domain.', 'staticberg' )
		: sprintf(
				/* translators: %s: folder path, such as /field-notes/. */
				__( 'Links will start with %s.', 'staticberg' ),
				path
			);
}
