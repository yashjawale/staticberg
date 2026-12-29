/**
 * Offers one newer version of a theme or plugin, and installs it after confirmation.
 */
import { Button, Modal } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { speak } from '@wordpress/a11y';
import { __, sprintf } from '@wordpress/i18n';
import { Link, Notice, Stack } from '@wordpress/ui';
import { errorMessage } from '../api';
import type { Release } from '../types';

type Props = {
	update: Release;
	// Already translated, since the sentences differ between a theme and a plugin.
	text: {
		available: string;
		button: string;
		// Accessible name of the button, where several look alike; it must contain `button`.
		buttonLabel?: string;
		forbidden: string;
		confirmTitle: string;
		confirm: string;
		updated: string;
		// Shown when the server did not say what happened.
		unknown: string;
	};
	canUpdate: boolean;
	// A build or another update is using the site.
	isBlocked: boolean;
	install: () => Promise< unknown >;
	onUpdated: () => void;
};

export function UpdateNotice( {
	update,
	text,
	canUpdate,
	isBlocked,
	install,
	onUpdated,
}: Props ) {
	const [ isConfirming, setIsConfirming ] = useState( false );
	const [ isUpdating, setIsUpdating ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ updated, setUpdated ] = useState( '' );
	const success = useRef< HTMLDivElement >( null );

	// The pressed button is gone after an update; put focus on what took its place.
	useEffect( () => {
		if ( updated ) {
			success.current?.focus();
		}
	}, [ updated ] );

	async function confirm(): Promise< void > {
		setIsConfirming( false );
		setIsUpdating( true );
		setError( '' );
		try {
			await install();
			setUpdated( text.updated );
			speak( text.updated );
			onUpdated();
		} catch ( caught ) {
			const reason = errorMessage( caught, text.unknown );
			setError( reason );
			speak( reason, 'assertive' );
		} finally {
			setIsUpdating( false );
		}
	}

	if ( updated ) {
		return (
			<div ref={ success } tabIndex={ -1 }>
				<Notice.Root intent="success">
					<Notice.Description>{ updated }</Notice.Description>
				</Notice.Root>
			</div>
		);
	}
	const changes = `${ update.repository.replace( /\.git$/, '' ) }/compare/${
		update.currentCommit
	}...${ update.commit }`;

	return (
		<>
			<Notice.Root intent="info">
				<Notice.Description>
					<Stack direction="column" gap="sm" align="flex-start">
						<span>{ text.available }</span>
						<Link href={ changes } openInNewTab>
							{ __( 'See what changed on GitHub', 'staticberg' ) }
						</Link>
						{ canUpdate ? (
							<Button
								variant="secondary"
								onClick={ () => setIsConfirming( true ) }
								isBusy={ isUpdating }
								disabled={ isUpdating || isBlocked }
								accessibleWhenDisabled
								aria-label={ text.buttonLabel }
								__next40pxDefaultSize
							>
								{ text.button }
							</Button>
						) : (
							<span>{ text.forbidden }</span>
						) }
					</Stack>
				</Notice.Description>
			</Notice.Root>
			{ error && (
				<Notice.Root intent="error">
					<Notice.Description>{ error }</Notice.Description>
				</Notice.Root>
			) }
			{ isConfirming && (
				<Modal
					title={ text.confirmTitle }
					onRequestClose={ () => setIsConfirming( false ) }
					size="small"
				>
					{ /* A div, because the dialog renders outside the screen's styles and a paragraph would keep WordPress's margins. */ }
					<Stack direction="column" gap="lg">
						<div>
							{ sprintf(
								/* translators: 1: what is replaced and by which tag, 2: short commit SHA, 3: GitHub repository URL. */
								__(
									'%1$s (commit %2$s) from %3$s. Its code runs on this site, so continue only if you trust it.',
									'staticberg'
								),
								text.confirm,
								update.commit.slice( 0, 7 ),
								update.repository
							) }
						</div>
						<Stack direction="row" gap="sm" justify="flex-end">
							<Button
								variant="tertiary"
								onClick={ () => setIsConfirming( false ) }
								__next40pxDefaultSize
							>
								{ __( 'Cancel', 'staticberg' ) }
							</Button>
							<Button
								variant="primary"
								onClick={ confirm }
								__next40pxDefaultSize
							>
								{ text.button }
							</Button>
						</Stack>
					</Stack>
				</Modal>
			) }
		</>
	);
}
