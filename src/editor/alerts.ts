/**
 * Alerts as variations of the group block, so that their content stays without the plugin.
 */
import { registerBlockVariation } from '@wordpress/blocks';
import { __ } from '@wordpress/i18n';
import { getKindLabel, type Kind } from './alert-kind';

/**
 * Registers one variation for each kind of alert. Their classes are the ones Markdown alerts have.
 */
export function registerAlerts(): void {
	const alerts: { type: Kind; name: string; icon: string }[] = [
		{
			type: 'note',
			name: __( 'Note alert', 'staticberg' ),
			icon: 'info',
		},
		{
			type: 'tip',
			name: __( 'Tip alert', 'staticberg' ),
			icon: 'lightbulb',
		},
		{
			type: 'important',
			name: __( 'Important alert', 'staticberg' ),
			icon: 'megaphone',
		},
		{
			type: 'warning',
			name: __( 'Warning alert', 'staticberg' ),
			icon: 'warning',
		},
		{
			type: 'caution',
			name: __( 'Caution alert', 'staticberg' ),
			icon: 'dismiss',
		},
	];

	for ( const { type, name, icon } of alerts ) {
		registerBlockVariation( 'core/group', {
			name: `staticberg-alert-${ type }`,
			title: name,
			description: __(
				'A highlighted aside with a title.',
				'staticberg'
			),
			keywords: [ 'alert', 'callout' ],
			icon,
			// Not offered as a transform, which would change the color and leave the old title. The Alert panel changes both.
			scope: [ 'inserter' ],
			attributes: {
				className: `markdown-alert markdown-alert-${ type }`,
			},
			innerBlocks: [
				[
					'core/paragraph',
					{
						className: 'markdown-alert-title',
						content: `<strong>${ getKindLabel( type ) }</strong>`,
					},
				],
				[ 'core/paragraph', {} ],
			],
			isActive: [ 'className' ],
		} );
	}
}
