/**
 * Formats values for the admin screen.
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Formats a Unix time in the user's locale.
 *
 * @param seconds Unix time.
 * @return Date and time.
 */
export function formatTime( seconds: number ): string {
	return new Intl.DateTimeFormat(
		document.documentElement.lang || undefined,
		{ dateStyle: 'medium', timeStyle: 'short' }
	).format( new Date( seconds * 1000 ) );
}

/**
 * Formats a file size.
 *
 * @param bytes Size in bytes.
 * @return Size in KB or MB.
 */
export function formatSize( bytes: number ): string {
	if ( bytes < 1024 * 1024 ) {
		return sprintf(
			/* translators: %d: file size in kilobytes. */
			__( '%d KB', 'staticberg' ),
			Math.ceil( bytes / 1024 )
		);
	}

	return sprintf(
		/* translators: %s: file size in megabytes. */
		__( '%s MB', 'staticberg' ),
		( bytes / 1024 / 1024 ).toFixed( 1 )
	);
}
