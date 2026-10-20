import { Notice } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, Card, InputControl, Stack } from '@wordpress/ui';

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

	function handleSubmit( event: { preventDefault: () => void } ): void {
		try {
			const url = new URL( destination );
			if ( ! [ 'http:', 'https:' ].includes( url.protocol ) ) {
				throw new Error( 'Invalid protocol' );
			}
		} catch {
			event.preventDefault();
			setError(
				__(
					'Enter a valid HTTP or HTTPS destination URL.',
					'staticberg'
				)
			);
		}
	}

	return (
		<Card.Root className="staticberg-export-card">
			<Card.Header>
				<Card.Title>
					{ __( 'Staticberg Export', 'staticberg' ) }
				</Card.Title>
			</Card.Header>
			<Card.Content>
				<Stack direction="column" gap="md">
					<p>
						{ __(
							'Build a static copy of your homepage and download it as a ZIP file.',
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
						<Stack direction="column" gap="md" align="stretch">
							<InputControl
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
								onValueChange={ ( value ) => {
									setDestination( value );
									setError( '' );
								} }
							/>
							<div className="staticberg-export-submit">
								<Button type="submit">
									{ __(
										'Build and download ZIP',
										'staticberg'
									) }
								</Button>
							</div>
						</Stack>
					</form>
				</Stack>
			</Card.Content>
		</Card.Root>
	);
}
