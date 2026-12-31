/**
 * Changing the kind of an alert.
 */
import { describe, expect, it } from 'vitest';
import { getAlertKind, retitle, setAlertKind } from '../alert-kind';

describe( 'getAlertKind', () => {
	it( 'needs both of an alert’s classes', () => {
		expect( getAlertKind( 'wide markdown-alert markdown-alert-tip' ) ).toBe(
			'tip'
		);
		expect( getAlertKind( 'markdown-alert-tip' ) ).toBe( '' );
		expect( getAlertKind( 'markdown-alert' ) ).toBe( '' );
		expect( getAlertKind() ).toBe( '' );
	} );
} );

describe( 'setAlertKind', () => {
	it( 'keeps the other classes in order', () => {
		expect(
			setAlertKind(
				'markdown-alert markdown-alert-note mine',
				'note',
				'caution'
			)
		).toBe( 'markdown-alert markdown-alert-caution mine' );
	} );
} );

describe( 'retitle', () => {
	it( 'renames a title that says its kind, keeping its formatting', () => {
		expect( retitle( '<strong>Note</strong>', 'note', 'warning' ) ).toBe(
			'<strong>Warning</strong>'
		);
	} );

	it( 'leaves a title the author wrote', () => {
		expect(
			retitle( '<strong>Note for admins</strong>', 'note', 'warning' )
		).toBeNull();
	} );
} );
