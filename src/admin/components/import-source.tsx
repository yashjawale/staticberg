/**
 * Loads an existing site's source into this empty WordPress: choose, check, confirm, import.
 */
import {
	Button,
	CheckboxControl,
	FormFileUpload,
	Spinner,
} from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { speak } from '@wordpress/a11y';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Card, Notice, Stack } from '@wordpress/ui';
import { api, errorMessage } from '../api';
import { describeCounts } from '../describe-counts';
import { formatSize } from '../format';
import { followImport } from '../follow-import';
import type { ImportState, ImportUpload } from '../types';

type Props = {
	state: ImportState;
	onClose: () => void;
};

type Busy = '' | 'uploading' | 'theme' | 'content' | 'checking';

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
	const [ upload, setUpload ] = useState< ImportUpload | null >( null );
	const [ busy, setBusy ] = useState< Busy >( '' );
	const [ error, setError ] = useState( '' );
	// The import stopped partway: nothing further can work until the site is reset.
	const [ isBroken, setIsBroken ] = useState( false );
	const [ isDone, setIsDone ] = useState( false );
	const [ removeSample, setRemoveSample ] = useState( false );
	const [ confirmTheme, setConfirmTheme ] = useState( false );
	const [ confirmPlugins, setConfirmPlugins ] = useState( false );
	const heading = useRef< HTMLHeadingElement >( null );
	const step = stepOf( upload, isDone );

	// Each step replaces the control that was used, so focus moves to its heading.
	useEffect( () => {
		heading.current?.focus();
	}, [ step ] );

	// Leaving stops the screen from sending the next step, which would leave the import half done.
	const isImporting = busy === 'theme' || busy === 'content';
	useEffect( () => {
		if ( ! isImporting ) {
			return;
		}
		const warn = ( event: BeforeUnloadEvent ) => event.preventDefault();
		window.addEventListener( 'beforeunload', warn );

		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ isImporting ] );

	async function choose( file: File | undefined ): Promise< void > {
		if ( ! file ) {
			return;
		}
		setError( '' );
		// The server drops an oversized request without saying why, so check first.
		if ( file.size > state.maxUploadBytes ) {
			setError(
				sprintf(
					/* translators: 1: size of the chosen file, 2: largest size accepted. */
					__(
						'This file is %1$s, and this server accepts up to %2$s. Raise the upload limit or use "wp staticberg import".',
						'staticberg'
					),
					formatSize( file.size ),
					formatSize( state.maxUploadBytes )
				)
			);
			return;
		}
		setBusy( 'uploading' );
		try {
			setUpload( await api.uploadSource( file ) );
			setRemoveSample( false );
			setConfirmTheme( false );
			setConfirmPlugins( false );
			speak(
				__(
					'The source was checked. Nothing has changed yet.',
					'staticberg'
				)
			);
		} catch ( caught ) {
			setError(
				errorMessage(
					caught,
					__( 'The file could not be uploaded.', 'staticberg' )
				)
			);
		} finally {
			setBusy( '' );
		}
	}

	async function run( source: ImportUpload ): Promise< void > {
		let current: Busy = 'theme';
		const finish = () => {
			setIsDone( true );
			speak( __( 'Your site was imported.', 'staticberg' ) );
		};
		setError( '' );
		setBusy( current );
		speak( __( 'Preparing the theme and plugins.', 'staticberg' ) );
		try {
			// Also needed when the theme and plugins are already active: this checks that they are the declared ones.
			await api.installTheme(
				source.id,
				confirmTheme,
				confirmPlugins,
				removeSample
			);
			current = 'content';
			setBusy( current );
			speak( __( 'Importing your content.', 'staticberg' ) );
			await api.importSource( source.id, removeSample );
			finish();
		} catch ( caught ) {
			const { code, data } = ( caught ?? {} ) as {
				code?: string;
				data?: { partial?: boolean };
			};
			// A server or proxy can drop a long request while the import carries on, so ask how it went.
			if (
				current === 'content' &&
				! code?.startsWith( 'staticberg_' )
			) {
				setBusy( 'checking' );
				speak(
					__( 'Checking whether the import finished.', 'staticberg' )
				);
				const outcome = await followImport( source.id );
				if ( outcome.status === 'succeeded' ) {
					finish();
				} else {
					setIsBroken( outcome.partial );
					setError( outcome.message );
				}
				return;
			}
			setIsBroken( !! data?.partial );
			if ( code === 'staticberg_no_upload' ) {
				setUpload( null );
			}
			setError(
				errorMessage(
					caught,
					current === 'content'
						? __(
								'The import did not finish, and the site may hold part of the source. Reset the site before trying again.',
								'staticberg'
							)
						: __(
								'Preparing the theme and plugins did not finish. Reload the page and try again.',
								'staticberg'
							)
				)
			);
		} finally {
			setBusy( '' );
		}
	}

	async function cancel(): Promise< void > {
		if ( upload ) {
			try {
				await api.discardUpload();
			} catch ( caught ) {
				setError(
					errorMessage(
						caught,
						__(
							'The uploaded file could not be deleted.',
							'staticberg'
						)
					)
				);
				return;
			}
		}
		onClose();
	}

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
					{ error && (
						<Notice.Root
							intent="error"
							className="staticberg-notice"
						>
							<Notice.Description>{ error }</Notice.Description>
						</Notice.Root>
					) }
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
							removeSample={ removeSample }
							confirmTheme={ confirmTheme }
							confirmPlugins={ confirmPlugins }
							onRemoveSample={ setRemoveSample }
							onConfirmTheme={ setConfirmTheme }
							onConfirmPlugins={ setConfirmPlugins }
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

type ReviewProps = {
	upload: ImportUpload;
	busy: Busy;
	isBroken: boolean;
	removeSample: boolean;
	confirmTheme: boolean;
	confirmPlugins: boolean;
	onRemoveSample: ( value: boolean ) => void;
	onConfirmTheme: ( value: boolean ) => void;
	onConfirmPlugins: ( value: boolean ) => void;
	onImport: () => void;
};

/**
 * Shows what an upload holds and asks for each change it needs consent for.
 *
 * @param props                  Component properties.
 * @param props.upload           Checked upload.
 * @param props.busy             Step in progress, or an empty string.
 * @param props.isBroken         Whether an import already stopped partway.
 * @param props.removeSample     Whether deleting sample content is confirmed.
 * @param props.confirmTheme     Whether installing or activating the theme is confirmed.
 * @param props.confirmPlugins   Whether installing or activating plugins is confirmed.
 * @param props.onRemoveSample   Receives a changed confirmation.
 * @param props.onConfirmTheme   Receives a changed confirmation.
 * @param props.onConfirmPlugins Receives a changed confirmation.
 * @param props.onImport         Starts the import.
 */
function Review( {
	upload,
	busy,
	isBroken,
	removeSample,
	confirmTheme,
	confirmPlugins,
	onRemoveSample,
	onConfirmTheme,
	onConfirmPlugins,
	onImport,
}: ReviewProps ) {
	const { theme, plugins, sampleContent } = upload;
	const isBusy = busy !== '';
	const pluginChanges = plugins.filter(
		( plugin ) => plugin.change !== 'none'
	);
	const isConfirmed =
		( ! sampleContent || removeSample ) &&
		( theme.change === 'none' || confirmTheme ) &&
		( pluginChanges.length === 0 || confirmPlugins );

	return (
		<>
			<dl className="staticberg-summary">
				<dt>{ __( 'Site', 'staticberg' ) }</dt>
				<dd>{ upload.title }</dd>
				<dt>{ __( 'Contents', 'staticberg' ) }</dt>
				<dd>{ describeCounts( upload.counts ).join( ', ' ) }</dd>
				<dt>{ __( 'Theme', 'staticberg' ) }</dt>
				<dd>{ theme.slug }</dd>
				{ plugins.length > 0 && (
					<>
						<dt>{ __( 'Plugins', 'staticberg' ) }</dt>
						<dd>
							{ plugins
								.map( ( plugin ) => plugin.slug )
								.join( ', ' ) }
						</dd>
					</>
				) }
				{ upload.destination && (
					<>
						<dt>{ __( 'Website address', 'staticberg' ) }</dt>
						<dd>
							{ upload.replaces
								? sprintf(
										/* translators: 1: the address the source records, 2: the address saved in this site's settings, which it replaces. */
										__(
											'%1$s (replaces the saved address %2$s)',
											'staticberg'
										),
										upload.destination,
										upload.replaces
									)
								: upload.destination }
						</dd>
					</>
				) }
			</dl>
			<Notice.Root intent="warning" className="staticberg-notice">
				<Notice.Description>
					{ __(
						'An import cannot be undone. If it fails partway, this WordPress site has to be reset before trying again.',
						'staticberg'
					) }
				</Notice.Description>
			</Notice.Root>
			{ sampleContent && (
				<CheckboxControl
					label={ __(
						'Delete the sample content WordPress created (Hello world!, Sample Page, Privacy Policy)',
						'staticberg'
					) }
					checked={ removeSample }
					onChange={ onRemoveSample }
					disabled={ isBusy }
				/>
			) }
			{ theme.change !== 'none' && (
				<CheckboxControl
					label={ themeConsent( theme ) }
					help={
						theme.change === 'install'
							? __(
									'Theme code runs on this site, so tick this only if you trust where it comes from.',
									'staticberg'
								)
							: undefined
					}
					checked={ confirmTheme }
					onChange={ onConfirmTheme }
					disabled={ isBusy }
				/>
			) }
			{ pluginChanges.length > 0 && (
				<>
					<CheckboxControl
						label={ sprintf(
							/* translators: %d: number of plugins. */
							_n(
								'Install and activate %d plugin',
								'Install and activate %d plugins',
								pluginChanges.length,
								'staticberg'
							),
							pluginChanges.length
						) }
						help={ __(
							'Plugin code runs on this site, so tick this only if you trust where it comes from.',
							'staticberg'
						) }
						checked={ confirmPlugins }
						onChange={ onConfirmPlugins }
						disabled={ isBusy }
					/>
					<ul className="staticberg-plugins">
						{ pluginChanges.map( ( plugin ) => (
							<li key={ plugin.slug }>{ plugin.origin }</li>
						) ) }
					</ul>
				</>
			) }
			{ ( busy === 'theme' ||
				busy === 'content' ||
				busy === 'checking' ) && (
				<p>
					<Spinner />
					{ progressText( busy ) }
				</p>
			) }
			{ ! isBroken && (
				<Button
					variant="primary"
					onClick={ onImport }
					isBusy={ isBusy }
					disabled={ isBusy || ! isConfirmed }
					accessibleWhenDisabled
					__next40pxDefaultSize
				>
					{ __( 'Import', 'staticberg' ) }
				</Button>
			) }
		</>
	);
}

/**
 * Words what the running step is doing.
 *
 * @param busy Step in progress.
 * @return Text shown beside the spinner.
 */
function progressText( busy: 'theme' | 'content' | 'checking' ): string {
	if ( busy === 'theme' ) {
		return __(
			'Preparing the theme and plugins. Keep this page open.',
			'staticberg'
		);
	}
	if ( busy === 'content' ) {
		return __(
			'Importing your content. Keep this page open.',
			'staticberg'
		);
	}

	return __(
		'The server did not answer in time. Checking whether the import finished.',
		'staticberg'
	);
}

/**
 * Words what agreeing to the theme change means.
 *
 * @param theme Theme of the upload.
 * @return Checkbox label.
 */
function themeConsent( theme: ImportUpload[ 'theme' ] ): string {
	if ( theme.change === 'activate' ) {
		return sprintf(
			/* translators: %s: theme directory name. */
			__( 'Activate the installed theme "%s"', 'staticberg' ),
			theme.slug
		);
	}
	if ( theme.origin === '' ) {
		return sprintf(
			/* translators: %s: theme directory name. */
			__(
				'Install and activate the theme "%s" from the files in this ZIP',
				'staticberg'
			),
			theme.slug
		);
	}

	return sprintf(
		/* translators: 1: theme directory name, 2: download URL. */
		__( 'Install and activate the theme "%1$s" from %2$s', 'staticberg' ),
		theme.slug,
		theme.origin
	);
}
