/**
 * Asks where the site will be published.
 */
import { Button, Dashicon, TextControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { speak } from '@wordpress/a11y';
import { __, sprintf } from '@wordpress/i18n';
import { Stack } from '@wordpress/ui';
import type { ReactNode } from 'react';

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

/**
 * Says what keeps a string from being the site's public address.
 *
 * The rules are those of `UrlParser::is_destination()`, so that what the field accepts the server does too.
 *
 * @param value Entered address, without surrounding spaces.
 * @return What to change, or an empty string for a usable address.
 */
function destinationProblem( value: string ): string {
	if ( /[ \t\n\r\f\v"'<>\\]/.test( value ) ) {
		return __(
			'Remove the spaces, quotation marks, angle brackets, or backslashes from the address.',
			'staticberg'
		);
	}
	if ( ! /^https?:\/\//i.test( value ) ) {
		return __(
			'Enter an address that starts with https:// or http://.',
			'staticberg'
		);
	}
	try {
		new URL( value );
	} catch {
		return __(
			'Enter a complete address, such as https://example.com/.',
			'staticberg'
		);
	}
	// Read from the text, because URL() drops an empty user name, query, or fragment, which the server refuses.
	if ( /^https?:\/\/[^/?#]*@/i.test( value ) ) {
		return __(
			'Remove the user name and password from the address.',
			'staticberg'
		);
	}
	if ( value.includes( '?' ) ) {
		return __(
			'Remove the "?" and everything after it from the address.',
			'staticberg'
		);
	}
	if ( value.includes( '#' ) ) {
		return __(
			'Remove the "#" and everything after it from the address.',
			'staticberg'
		);
	}

	return '';
}

/**
 * Says what an address means for the links of the built site.
 *
 * @param value Entered address.
 * @return Explanation.
 */
export function describePath( value: string ): string {
	if ( destinationProblem( value.trim() ) ) {
		return __(
			'The public address, including the folder if the site is not at the top of its domain.',
			'staticberg'
		);
	}
	const path = new URL( value.trim() ).pathname.replace( /\/?$/, '/' );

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
