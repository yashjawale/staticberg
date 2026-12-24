/**
 * Asks where the site will be published.
 */
import { Button, TextControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Stack } from '@wordpress/ui';

type Props = {
	initialUrl: string;
	isBusy: boolean;
	submitLabel: string;
	formLabel: string;
	onSubmit: ( url: string ) => void;
	onChange?: () => void;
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

/**
 * Says what an address means for the links of the built site.
 *
 * @param value Entered address.
 * @return Explanation.
 */
export function describePath( value: string ): string {
	if ( ! isDestinationUrl( value ) ) {
		return __(
			'The public address, including the folder if the site is not at the top of its domain.',
			'staticberg'
		);
	}
	const path = new URL( value ).pathname.replace( /\/?$/, '/' );

	return path === '/'
		? __( 'The site will sit at the top of its domain.', 'staticberg' )
		: sprintf(
				/* translators: %s: folder path, such as /field-notes/. */
				__( 'Links will start with %s.', 'staticberg' ),
				path
			);
}

export function DestinationForm( {
	initialUrl,
	isBusy,
	submitLabel,
	formLabel,
	onSubmit,
	onChange,
}: Props ) {
	const [ url, setUrl ] = useState( initialUrl );
	const [ isInvalid, setIsInvalid ] = useState( false );

	return (
		<form
			className="staticberg-destination"
			aria-label={ formLabel }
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
							: describePath( url )
					}
					aria-invalid={ isInvalid }
					onChange={ ( value ) => {
						setUrl( value );
						setIsInvalid( false );
						onChange?.();
					} }
					__next40pxDefaultSize
				/>
				<Button
					variant="primary"
					type="submit"
					isBusy={ isBusy }
					disabled={ isBusy }
					accessibleWhenDisabled
					__next40pxDefaultSize
				>
					{ submitLabel }
				</Button>
			</Stack>
		</form>
	);
}
