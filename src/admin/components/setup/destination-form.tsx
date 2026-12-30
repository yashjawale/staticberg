/**
 * Asks where the site will be published.
 */
import { Button, Dashicon, TextControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { speak } from '@wordpress/a11y';
import { __ } from '@wordpress/i18n';
import { Stack } from '@wordpress/ui';
import type { ReactNode } from 'react';
import { describePath, destinationProblem } from '../../lib/destination';

type Props = {
	initialUrl: string;
	isBusy: boolean;
	submitLabel: string;
	formLabel: string;
	onSubmit: ( url: string ) => void;
	onChange?: () => void;
	// Further choices to make before submitting, placed above the button.
	children?: ReactNode;
};

export function DestinationForm( {
	initialUrl,
	isBusy,
	submitLabel,
	formLabel,
	onSubmit,
	onChange,
	children,
}: Props ) {
	const [ url, setUrl ] = useState( initialUrl );
	// Set on submit, so an address is not called wrong while it is still being typed.
	const [ problem, setProblem ] = useState( '' );

	return (
		<form
			className="staticberg-destination"
			aria-label={ formLabel }
			noValidate
			onSubmit={ ( event ) => {
				event.preventDefault();
				const address = url.trim();
				const found = destinationProblem( address );
				setProblem( found );
				if ( found ) {
					speak( found, 'assertive' );
					return;
				}
				// The server compares the scheme as written.
				onSubmit(
					address.replace( /^https?:/i, ( scheme ) =>
						scheme.toLowerCase()
					)
				);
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
						problem ? (
							// The icon marks it as an error for those who cannot tell the color apart.
							<span className="staticberg-destination__error">
								<Dashicon icon="warning" />
								{ problem }
							</span>
						) : (
							describePath( url )
						)
					}
					aria-invalid={ !! problem }
					onChange={ ( value ) => {
						setUrl( value );
						setProblem( '' );
						onChange?.();
					} }
					__next40pxDefaultSize
				/>
				{ children }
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
