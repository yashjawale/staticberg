/**
 * The kind of an alert, kept in the classes of its group, and the title that goes with it.
 */
import { __ } from '@wordpress/i18n';

export const KINDS = [
	'note',
	'tip',
	'important',
	'warning',
	'caution',
] as const;

/**
 * One of GitHub's kinds of alert.
 */
export type Kind = ( typeof KINDS )[ number ];

/**
 * Gets the name of a kind, which is also the title a new alert has.
 *
 * @param kind Kind of alert.
 * @return The translated name.
 */
export function getKindLabel( kind: Kind ): string {
	return {
		note: __( 'Note', 'staticberg' ),
		tip: __( 'Tip', 'staticberg' ),
		important: __( 'Important', 'staticberg' ),
		warning: __( 'Warning', 'staticberg' ),
		caution: __( 'Caution', 'staticberg' ),
	}[ kind ];
}

/**
 * Reads the kind of alert a group's classes make it.
 *
 * @param className Additional classes of the block.
 * @return The kind, or an empty string when the group is no alert.
 */
export function getAlertKind( className = '' ): Kind | '' {
	const names = className.split( /\s+/ );
	return names.includes( 'markdown-alert' )
		? ( KINDS.find( ( kind ) =>
				names.includes( `markdown-alert-${ kind }` )
			) ?? '' )
		: '';
}

/**
 * Changes the kind in an alert's classes, keeping the other classes and their order.
 *
 * @param className Additional classes of the block.
 * @param from      Present kind.
 * @param to        Wanted kind.
 * @return The classes.
 */
export function setAlertKind(
	className: string,
	from: Kind,
	to: Kind
): string {
	return className
		.split( /\s+/ )
		.map( ( name ) =>
			name === `markdown-alert-${ from }`
				? `markdown-alert-${ to }`
				: name
		)
		.join( ' ' );
}

/**
 * Renames a title that still says its kind.
 *
 * @param content Title as HTML.
 * @param from    Present kind.
 * @param to      Wanted kind.
 * @return The new title, or null to leave one the author wrote.
 */
export function retitle(
	content: string,
	from: Kind,
	to: Kind
): string | null {
	const text = content.replace( /<[^>]*>/g, '' ).trim();
	// An imported title is in the site's language, or English, whatever the editor's language is.
	const english = from.charAt( 0 ).toUpperCase() + from.slice( 1 );
	return text === getKindLabel( from ) || text === english
		? content.replace( text, getKindLabel( to ) )
		: null;
}
