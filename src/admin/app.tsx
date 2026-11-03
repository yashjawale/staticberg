import {
	Button,
	Card,
	CardBody,
	Flex,
	Notice,
	TextControl,
} from '@wordpress/components';
import { useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

declare global {
	interface Window {
		staticbergAdmin: {
			actionUrl: string;
			nonce: string;
			error: string;
		sourceNonce: string;
			sourceError: string;
			sourceNotice: string;
		hasSource: boolean;
		};
	}
}

export function ExportApp() {
	const [ destination, setDestination ] = useState( '' );
	const [ error, setError ] = useState( window.staticbergAdmin.error );
	const [ sourceError ] = useState( window.staticbergAdmin.sourceError );
	const [ sourceNotice ] = useState( window.staticbergAdmin.sourceNotice );
	const [ isSubmitting, setIsSubmitting ] = useState( false );
	// React state updates after this handler returns; the ref blocks rapid duplicate submissions synchronously.
	const isSubmittingRef = useRef( false );

	async function handleSubmit( event: {
		preventDefault: () => void;
		currentTarget: HTMLFormElement;
	} ): Promise< void > {
		event.preventDefault();
		if ( isSubmittingRef.current ) {
			return;
		}
		try {
			const url = new URL( destination );
			if ( ! [ 'http:', 'https:' ].includes( url.protocol ) ) {
				throw new Error( 'Invalid protocol' );
			}
		} catch {
			setError(
				__(
					'Enter a valid HTTP or HTTPS destination URL.',
					'staticberg'
				)
			);
			return;
		}

		setError( '' );
		isSubmittingRef.current = true;
		setIsSubmitting( true );
		try {
			const response = await fetch( window.staticbergAdmin.actionUrl, {
				method: 'POST',
				body: new FormData( event.currentTarget ),
				credentials: 'same-origin',
				headers: { Accept: 'application/json' },
			} );
			const contentType = response.headers.get( 'content-type' ) || '';
			if (
				! response.ok ||
				! contentType.includes( 'application/zip' )
			) {
				let message = response.redirected
					? __(
							'Your admin session may have expired. Refresh the page and try again.',
							'staticberg'
						)
					: __(
							'The server returned an unexpected response. Refresh the page and try again.',
							'staticberg'
						);
				if (
					! response.ok &&
					contentType.includes( 'application/json' )
				) {
					try {
						const result = await response.json();
						if ( typeof result?.data?.message === 'string' ) {
							message = result.data.message;
						}
					} catch {
						// Keep the translated fallback initialized above instead of surfacing a JSON parse error.
					}
				}
				throw new Error( message );
			}

			const downloadUrl = URL.createObjectURL( await response.blob() );
			const link = document.createElement( 'a' );
			link.href = downloadUrl;
			link.download = 'staticberg-export.zip';
			link.click();
			window.setTimeout( () => URL.revokeObjectURL( downloadUrl ), 1000 );
		} catch ( caughtError ) {
			setError(
				caughtError instanceof Error
					? caughtError.message
					: __( 'The export failed. Please try again.', 'staticberg' )
			);
		} finally {
			isSubmittingRef.current = false;
			setIsSubmitting( false );
		}
	}

	return (
		<Card className="staticberg-export-card">
			<CardBody>
				<h1>{ __( 'Staticberg Export', 'staticberg' ) }</h1>
				<Flex direction="column" gap={ 4 } align="stretch">
					<p>
						{ __(
							'Build a static copy of your published pages and posts and download it as a ZIP file.',
							'staticberg'
						) }
					</p>
					{ error && (
						<Notice status="error" isDismissible={ false }>
							{ error }
						</Notice>
					) }
					{ sourceError && (
						<Notice status="error" isDismissible={ false }>
							{ sourceError }
						</Notice>
					) }
					{ sourceNotice && (
						<Notice status="success" isDismissible={ false }>
							{ sourceNotice }
						</Notice>
					) }
					<section aria-label={ __( 'Portable source', 'staticberg' ) }>
						<h2>{ __( 'Portable source', 'staticberg' ) }</h2>
						<p>
							{ window.staticbergAdmin.hasSource
								? __(
									'Source export automatically merges supported workspace edits into the retained snapshot. Switching this workspace to another source is not supported yet.',
									'staticberg'
								)
								: __(
									'Export supported published content and settings as a new source ZIP, or import an existing source ZIP.',
									'staticberg'
								) }
						</p>
						{ window.staticbergAdmin.hasSource && (
							<p>
								{ __(
									'Import is disabled because this workspace is already linked to a source.',
									'staticberg'
								) }
							</p>
						) }
						{ ! window.staticbergAdmin.hasSource && (
							<p>
								{ __(
									'First export links this workspace to a new source and adopts supported published posts/pages and site settings. It excludes drafts, private content, custom post types, and arbitrary plugin data. The active theme is included only if it is a valid local block theme.',
									'staticberg'
								) }
							</p>
						) }
						<form
							method="post"
							action={ window.staticbergAdmin.actionUrl }
							encType="multipart/form-data"
							onSubmit={ ( event ) => {
								if (
									! window.confirm(
										__(
											'Importing this source may install missing locked plugins or themes and activate them. Activation can run third-party code. Existing packages will not be replaced. Continue?',
											'staticberg'
										)
									)
								) {
									event.preventDefault();
								}
							} }
						>
							<input
								type="hidden"
								name="action"
								value="staticberg_import_source"
							/>
							<input
								type="hidden"
								name="setup_dependencies"
								value="1"
							/>
							<input
								type="hidden"
								name="_wpnonce"
								value={ window.staticbergAdmin.sourceNonce }
							/>
							<label htmlFor="staticberg-source-zip">
								{ __( 'Source ZIP file', 'staticberg' ) }
							</label>
							<input
								id="staticberg-source-zip"
								type="file"
								name="source_zip"
								accept=".zip,application/zip"
								required
								disabled={ window.staticbergAdmin.hasSource }
							/>
							<Button
								variant="secondary"
								type="submit"
								disabled={ window.staticbergAdmin.hasSource }
							>
								{ __( 'Import source ZIP', 'staticberg' ) }
							</Button>
						</form>
						<form
							method="post"
							action={ window.staticbergAdmin.actionUrl }
							onSubmit={ ( event ) => {
								if (
									! window.staticbergAdmin.hasSource &&
									! window.confirm(
										__(
											'First export will link this workspace and adopt supported published content and settings into a new source. Continue?',
											'staticberg'
										)
									)
								) {
									event.preventDefault();
								}
							} }
						>
							<input
								type="hidden"
								name="action"
								value="staticberg_export_source"
							/>
							<input
								type="hidden"
								name="_wpnonce"
								value={ window.staticbergAdmin.sourceNonce }
							/>
							<Button variant="primary" type="submit">
								{ __( 'Download source ZIP', 'staticberg' ) }
							</Button>
						</form>
					</section>
					<form
						method="post"
						action={ window.staticbergAdmin.actionUrl }
						aria-label={ __( 'Static site export', 'staticberg' ) }
						onSubmit={ handleSubmit }
					>
						<input
							type="hidden"
							name="action"
							value="staticberg_export_homepage"
						/>
						<input
							type="hidden"
							name="_wpnonce"
							value={ window.staticbergAdmin.nonce }
						/>
						<Flex direction="column" gap={ 4 } align="stretch">
							<TextControl
								className="staticberg-destination-control"
								label={ __(
									'Published destination URL',
									'staticberg'
								) }
								type="url"
								name="destination_url"
								value={ destination }
								placeholder={ __(
									'https://example.com/my-project/',
									'staticberg'
								) }
								required
								onChange={ ( value ) => {
									setDestination( value );
									setError( '' );
								} }
							/>
							<div className="staticberg-export-submit">
								<Button
									variant="primary"
									type="submit"
									disabled={ isSubmitting }
								>
									{ isSubmitting
										? __( 'Building export…', 'staticberg' )
										: __(
												'Build and download ZIP',
												'staticberg'
											) }
								</Button>
							</div>
						</Flex>
					</form>
				</Flex>
			</CardBody>
		</Card>
	);
}
