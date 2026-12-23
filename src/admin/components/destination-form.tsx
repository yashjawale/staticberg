/**
 * Asks where the site will be published and starts a build.
 */
import { Button, TextControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Stack } from '@wordpress/ui';

type Props = {
	initialUrl: string;
	isStarting: boolean;
	submitLabel: string;
	onSubmit: ( url: string ) => void;
};

/**
 * Tells whether a string can be a site's public address.
 *
 * @param value Entered address.
 * @return True for an HTTP or HTTPS URL.
 */
export function isDestinationUrl( value: string ): boolean {
	try {
		return [ 'http:', 'https:' ].includes( new URL( value ).protocol );
	} catch {
		return false;
	}
}

export function DestinationForm( {
	initialUrl,
	isStarting,
	submitLabel,
	onSubmit,
}: Props ) {
	const [ url, setUrl ] = useState( initialUrl );
	const [ isInvalid, setIsInvalid ] = useState( false );

	return (
		<form
			className="staticberg-destination"
			aria-label={ __( 'Build the static site', 'staticberg' ) }
			noValidate
			onSubmit={ ( event ) => {
				event.preventDefault();
				if ( ! isDestinationUrl( url ) ) {
					setIsInvalid( true );
					return;
				}
				onSubmit( url );
			} }
		>
			<Stack direction="column" gap="md" align="flex-start">
				<TextControl
					className="staticberg-destination__url"
					label={ __( 'Where will the site live?', 'staticberg' ) }
					type="url"
					value={ url }
					required
					placeholder="https://example.com/my-project/"
					help={
						isInvalid
							? __(
									'Enter a valid HTTP or HTTPS destination URL.',
									'staticberg'
								)
							: __(
									'The public address, including the folder if the site is not at the top of its domain.',
									'staticberg'
								)
					}
					aria-invalid={ isInvalid }
					onChange={ ( value ) => {
						setUrl( value );
						setIsInvalid( false );
					} }
					__next40pxDefaultSize
				/>
				<Button
					variant="primary"
					type="submit"
					isBusy={ isStarting }
					disabled={ isStarting }
					accessibleWhenDisabled
					__next40pxDefaultSize
				>
					{ submitLabel }
				</Button>
			</Stack>
		</form>
	);
}
