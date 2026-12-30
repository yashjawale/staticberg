/**
 * Loads an existing site's source into this empty WordPress: choose, check, confirm, import.
 */
import { Button, FormFileUpload } from '@wordpress/components';
import { useEffect, useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Card, Stack } from '@wordpress/ui';
import { useImport } from '../../hooks/use-import';
import { describeCounts } from '../../lib/describe-counts';
import { formatSize } from '../../lib/format';
import type { ImportState, ImportUpload } from '../../types';
import { Message } from '../shared/message';
import { Review } from './review';

type Props = {
	state: ImportState;
	onClose: () => void;
};

/**
 * Names the step the screen is on.
 *
 * @param upload Checked upload, if any.
 * @param isDone Whether the import finished.
 * @return Step key.
 */
function stepOf(
	upload: ImportUpload | null,
	isDone: boolean
): 'choose' | 'review' | 'done' {
	if ( isDone ) {
		return 'done';
	}

	return upload ? 'review' : 'choose';
}

export function ImportSource( { state, onClose }: Props ) {
	const {
		upload,
		busy,
		error,
		isBroken,
		isDone,
		consent,
		choose,
		run,
		cancel,
		changeConsent,
	} = useImport( state.maxUploadBytes, onClose );
	const heading = useRef< HTMLHeadingElement >( null );
	const step = stepOf( upload, isDone );

	// Each step replaces the control that was used, so focus moves to its heading.
	useEffect( () => {
		heading.current?.focus();
	}, [ step ] );

	return (
		<Card.Root>
			<Card.Content>
				<Stack direction="column" gap="md" align="flex-start">
					<h2 ref={ heading } tabIndex={ -1 }>
						{ step === 'choose' &&
							__( 'Load a site from its source', 'staticberg' ) }
						{ step === 'review' &&
							__( 'Check what will be imported', 'staticberg' ) }
						{ step === 'done' &&
							__( 'Your site was imported', 'staticberg' ) }
					</h2>
					{ error && <Message intent="error">{ error }</Message> }
					{ step === 'choose' && (
						<>
							<p>
								{ __(
									'Choose a ZIP of the source, with the .staticberg folder at its top level, such as the one from the Source tab. A ZIP downloaded from GitHub wraps everything in a folder: unzip it and zip what is inside.',
									'staticberg'
								) }
							</p>
							<p>
								{ sprintf(
									/* translators: %s: largest size accepted. */
									__(
										'Nothing changes until you confirm on the next screen. This server accepts files of up to %s.',
										'staticberg'
									),
									formatSize( state.maxUploadBytes )
								) }
							</p>
							<FormFileUpload
								accept=".zip"
								onChange={ ( event ) => {
									choose( event.currentTarget.files?.[ 0 ] );
									// Lets the same file be chosen again after a failure.
									event.currentTarget.value = '';
								} }
								render={ ( { openFileDialog } ) => (
									<Button
										variant="primary"
										onClick={ openFileDialog }
										isBusy={ busy === 'uploading' }
										disabled={ busy === 'uploading' }
										accessibleWhenDisabled
										__next40pxDefaultSize
									>
										{ __(
											'Choose source ZIP',
											'staticberg'
										) }
									</Button>
								) }
							/>
						</>
					) }
					{ step === 'review' && upload && (
						<Review
							upload={ upload }
							busy={ busy }
							isBroken={ isBroken }
							consent={ consent }
							onConsent={ changeConsent }
							onImport={ () => run( upload ) }
						/>
					) }
					{ step === 'done' && upload && (
						<>
							<p>
								{ describeCounts( upload.counts ).join( ', ' ) }
							</p>
							<p>
								{ __(
									'Look through the site, then build it from the Staticberg screen.',
									'staticberg'
								) }
							</p>
							<Button
								variant="primary"
								// A reload picks up the imported title, language, permalinks, and theme.
								onClick={ () => window.location.reload() }
								__next40pxDefaultSize
							>
								{ __( 'Continue', 'staticberg' ) }
							</Button>
						</>
					) }
					{ step !== 'done' && (
						<Button
							variant="link"
							onClick={ cancel }
							disabled={ busy !== '' }
							accessibleWhenDisabled
						>
							{ isBroken
								? __( 'Close', 'staticberg' )
								: __( 'Cancel', 'staticberg' ) }
						</Button>
					) }
				</Stack>
			</Card.Content>
		</Card.Root>
	);
}
