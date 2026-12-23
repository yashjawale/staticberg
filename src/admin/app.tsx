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
		};
	}
}

export function ExportApp() {
	const [ destination, setDestination ] = useState( '' );
	const [ error, setError ] = useState( '' );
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
			} ).catch( () => {
				// No response at all, typically a time limit between the browser and PHP; the build can outlive it.
				throw new Error(
					__(
						'The server did not respond. The export may still be running, so wait a minute before trying again.',
						'staticberg'
					)
				);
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
					<form
						method="post"
						action={ window.staticbergAdmin.actionUrl }
						aria-label={ __( 'Static site export', 'staticberg' ) }
						onSubmit={ handleSubmit }
					>
						<input
							type="hidden"
							name="action"
							value="staticberg_export"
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
