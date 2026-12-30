/**
 * The language of a code block, kept as a `language-*` class so that the block stays an ordinary one.
 */

const PATTERN = /^language-(\S+)$/;

/**
 * Reads the language a block's classes name.
 *
 * @param className Additional classes of the block.
 * @return The language, or an empty string.
 */
export function getLanguage( className = '' ): string {
	for ( const name of className.split( /\s+/ ) ) {
		const match = PATTERN.exec( name );
		if ( match ) {
			return match[ 1 ];
		}
	}
	return '';
}

/**
 * Replaces the language in a block's classes, keeping the other classes.
 *
 * @param className Additional classes of the block.
 * @param language  Language to name, or an empty string for none.
 * @return The classes, or undefined when none are left, which removes the block's attribute.
 */
export function setLanguage(
	className: string | undefined,
	language: string
): string | undefined {
	const names = ( className ?? '' )
		.split( /\s+/ )
		.filter( ( name ) => name && ! PATTERN.test( name ) );
	if ( language ) {
		names.push( `language-${ language }` );
	}
	return names.join( ' ' ) || undefined;
}
