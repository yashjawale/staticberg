/**
 * Says when the theme's repository has a newer version, and installs it on request.
 */
import { Button, Modal } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { speak } from '@wordpress/a11y';
import { __, sprintf } from '@wordpress/i18n';
import { Link, Notice, Stack } from '@wordpress/ui';
import { api, errorMessage } from '../api';
import type { ThemeUpdateState } from '../types';

type Props = {
	// A build renders with the theme, so it is not replaced meanwhile.
	isBuilding: boolean;
	// The last build no longer matches the site.
	onUpdated: () => void;
};

export function ThemeUpdate( { isBuilding, onUpdated }: Props ) {
	const [ state, setState ] = useState< ThemeUpdateState | null >( null );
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

	useEffect( () => {
		// The dashboard works without this answer, so a failed request shows nothing.
		api.themeUpdate().then( setState, () => {} );
	}, [] );

	async function install(): Promise< void > {
		const update = state?.update;
		if ( ! update ) {
			return;
		}
		setIsConfirming( false );
		setIsUpdating( true );
		setError( '' );
		try {
			await api.updateTheme( update.latest, update.commit );
			const message = sprintf(
				/* translators: 1: theme name, 2: tag such as v1.3.0. */
				__(
					'The theme "%1$s" is now at %2$s. Build the site again, and download the site source again if you keep it in Git.',
					'staticberg'
				),
				update.name,
				update.latest
			);
			setState( { ...state, update: null } );
			setUpdated( message );
			speak( message );
			onUpdated();
		} catch ( caught ) {
			const reason = errorMessage(
				caught,
				__(
					'The server did not answer, so the theme may or may not have been updated. Reload the page to check.',
					'staticberg'
				)
			);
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
	if ( state?.error ) {
		return (
			<Notice.Root intent="warning">
				<Notice.Description>
					{ sprintf(
						/* translators: %s: reason. */
						__(
							'Could not check for a theme update. %s',
							'staticberg'
						),
						state.error
					) }
				</Notice.Description>
			</Notice.Root>
		);
	}
	const update = state?.update;
	if ( ! update ) {
		return null;
	}
	const changes = `${ update.repository.replace( /\.git$/, '' ) }/compare/${
		update.currentCommit
	}...${ update.commit }`;

	return (
		<>
			<Notice.Root intent="info">
				<Notice.Description>
					<Stack direction="column" gap="sm" align="flex-start">
						<span>
							{ sprintf(
								/* translators: 1: theme name, 2: installed tag, 3: newer tag. */
								__(
									'Theme update available for "%1$s": %2$s → %3$s.',
									'staticberg'
								),
								update.name,
								update.current,
								update.latest
							) }
						</span>
						<Link href={ changes } openInNewTab>
							{ __( 'See what changed on GitHub', 'staticberg' ) }
						</Link>
						{ state.canUpdate ? (
							<Button
								variant="secondary"
								onClick={ () => setIsConfirming( true ) }
								isBusy={ isUpdating }
								disabled={ isUpdating || isBuilding }
								accessibleWhenDisabled
								__next40pxDefaultSize
							>
								{ __( 'Update theme', 'staticberg' ) }
							</Button>
						) : (
							<span>
								{ __(
									'Your account cannot install themes on this site, so it cannot be updated here.',
									'staticberg'
								) }
							</span>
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
					title={ __( 'Update the theme?', 'staticberg' ) }
					onRequestClose={ () => setIsConfirming( false ) }
					size="small"
				>
					{ /* A div, because the dialog renders outside the screen's styles and a paragraph would keep WordPress's margins. */ }
					<Stack direction="column" gap="lg">
						<div>
							{ sprintf(
								/* translators: 1: theme name, 2: newer tag, 3: short commit SHA, 4: GitHub repository URL. */
								__(
									'This replaces "%1$s" with %2$s (commit %3$s) from %4$s. Theme code runs on this site, so continue only if you trust it.',
									'staticberg'
								),
								update.name,
								update.latest,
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
								onClick={ install }
								__next40pxDefaultSize
							>
								{ __( 'Update theme', 'staticberg' ) }
							</Button>
						</Stack>
					</Stack>
				</Modal>
			) }
		</>
	);
}
