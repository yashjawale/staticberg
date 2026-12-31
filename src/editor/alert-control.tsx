/**
 * A choice of kind for an alert already on the page.
 */
import { InspectorControls } from '@wordpress/block-editor';
import { PanelBody, SelectControl } from '@wordpress/components';
import { createHigherOrderComponent } from '@wordpress/compose';
import { useRegistry, useSelect } from '@wordpress/data';
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';
import {
	KINDS,
	getAlertKind,
	getKindLabel,
	retitle,
	setAlertKind,
	type Kind,
} from './alert-kind';

/**
 * The part of a block the control uses.
 */
type Block = {
	clientId: string;
	name: string;
	attributes: { className?: string; content?: unknown };
	innerBlocks: Block[];
};

/**
 * The part of the block editor's store the control reads.
 */
type Blocks = {
	getBlock: ( clientId: string ) => Block | null;
	getBlockRootClientId: ( clientId: string ) => string | null;
};

/**
 * Shows the control where the selected block is an alert or directly inside one, which is what a click on
 * an alert selects.
 *
 * @param props          Component props.
 * @param props.clientId Editor identifier of the selected block.
 * @return The control, or nothing outside an alert.
 */
function AlertKindControl( { clientId }: { clientId: string } ) {
	const registry = useRegistry();
	const alert = useSelect(
		( select ) => {
			const blocks = select( 'core/block-editor' ) as unknown as Blocks;
			for ( const id of [
				clientId,
				blocks.getBlockRootClientId( clientId ),
			] ) {
				const block = id ? blocks.getBlock( id ) : null;
				if (
					block?.name === 'core/group' &&
					getAlertKind( block.attributes.className )
				) {
					return block;
				}
			}
			return null;
		},
		[ clientId ]
	);
	const kind = getAlertKind( alert?.attributes.className );
	if ( ! alert || ! kind ) {
		return null;
	}

	const change = ( next: Kind ) => {
		const { updateBlockAttributes } = registry.dispatch(
			'core/block-editor'
		) as unknown as {
			updateBlockAttributes: (
				id: string,
				attributes: Block[ 'attributes' ]
			) => void;
		};
		// Batched, so that one undo takes the color and the title back together.
		registry.batch( () => {
			updateBlockAttributes( alert.clientId, {
				className: setAlertKind(
					alert.attributes.className ?? '',
					kind,
					next
				),
			} );
			const title = alert.innerBlocks.find( ( block ) =>
				block.attributes.className
					?.split( /\s+/ )
					.includes( 'markdown-alert-title' )
			);
			const content =
				title &&
				retitle( String( title.attributes.content ?? '' ), kind, next );
			if ( title && content ) {
				updateBlockAttributes( title.clientId, { content } );
			}
		} );
	};

	return (
		<InspectorControls>
			<PanelBody title={ __( 'Alert', 'staticberg' ) }>
				<SelectControl
					__next40pxDefaultSize
					label={ __( 'Kind', 'staticberg' ) }
					help={ __(
						'A title you have not rewritten changes with it.',
						'staticberg'
					) }
					value={ kind }
					options={ KINDS.map( ( value ) => ( {
						value,
						label: getKindLabel( value ),
					} ) ) }
					onChange={ ( value: string ) => change( value as Kind ) }
				/>
			</PanelBody>
		</InspectorControls>
	);
}

/**
 * Adds the control to the settings of an alert's blocks.
 */
export function registerAlertControl(): void {
	const withAlertKind = createHigherOrderComponent(
		(
			BlockEdit: React.ComponentType< {
				clientId: string;
				isSelected: boolean;
			} >
		) =>
			function AlertKind( props: {
				clientId: string;
				isSelected: boolean;
			} ) {
				return (
					<>
						<BlockEdit { ...props } />
						{ props.isSelected && (
							<AlertKindControl clientId={ props.clientId } />
						) }
					</>
				);
			},
		'withStaticbergAlertKind'
	);

	addFilter( 'editor.BlockEdit', 'staticberg/alert-kind', withAlertKind );
}
