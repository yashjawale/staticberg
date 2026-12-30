/**
 * Alerts as variations of the group block, so that their content stays without the plugin.
 */
import { registerBlockVariation } from '@wordpress/blocks';
import { __ } from '@wordpress/i18n';

/**
 * Registers one variation for each kind of alert. Their classes are the ones Markdown alerts have.
 */
export function registerAlerts(): void {
	const alerts = [
		{
			type: 'note',
			label: __( 'Note', 'staticberg' ),
			name: __( 'Note alert', 'staticberg' ),
			icon: 'info',
		},
		{
			type: 'tip',
			label: __( 'Tip', 'staticberg' ),
			name: __( 'Tip alert', 'staticberg' ),
			icon: 'lightbulb',
		},
		{
			type: 'important',
			label: __( 'Important', 'staticberg' ),
			name: __( 'Important alert', 'staticberg' ),
			icon: 'megaphone',
		},
		{
			type: 'warning',
			label: __( 'Warning', 'staticberg' ),
			name: __( 'Warning alert', 'staticberg' ),
			icon: 'warning',
		},
		{
			type: 'caution',
			label: __( 'Caution', 'staticberg' ),
			name: __( 'Caution alert', 'staticberg' ),
			icon: 'dismiss',
		},
	];

	for ( const { type, label, name, icon } of alerts ) {
		registerBlockVariation( 'core/group', {
			name: `staticberg-alert-${ type }`,
			title: name,
			description: __(
				'A highlighted aside with a title.',
				'staticberg'
			),
			keywords: [ 'alert', 'callout' ],
			icon,
			// Not offered as a transform, which would change the color and leave the old title.
			scope: [ 'inserter' ],
			attributes: { className: `markdown-alert markdown-alert-${ type }` },
			innerBlocks: [
				[
					'core/paragraph',
					{
						className: 'markdown-alert-title',
						content: `<strong>${ label }</strong>`,
					},
				],
				[ 'core/paragraph', {} ],
			],
			isActive: [ 'className' ],
		} );
	}
}
