/**
 * Lists the plugins a rebuild will install, and installs one from a GitHub repository.
 */
import { Button, CheckboxControl, TextControl } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { speak } from '@wordpress/a11y';
import { __, sprintf } from '@wordpress/i18n';
import { Card, Notice, Stack } from '@wordpress/ui';
import { api, errorMessage } from '../api';
import type { PluginState } from '../types';

type Props = {
	plugins: PluginState[];
	canInstall: boolean;
	// The list and the source download no longer match the site.
	onInstalled: () => void;
};

export function Plugins( { plugins, canInstall, onInstalled }: Props ) {
	const [ isAdding, setIsAdding ] = useState( false );
	const [ repository, setRepository ] = useState( '' );
	const [ ref, setRef ] = useState( '' );
	const [ subdirectory, setSubdirectory ] = useState( '' );
	const [ isTrusted, setIsTrusted ] = useState( false );
	const [ isInstalling, setIsInstalling ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ installed, setInstalled ] = useState( '' );
	const success = useRef< HTMLDivElement >( null );

	// The pressed button is gone after an install; put focus on what took its place.
	useEffect( () => {
		if ( installed ) {
			success.current?.focus();
		}
	}, [ installed ] );

	async function install(): Promise< void > {
		setIsInstalling( true );
		setError( '' );
		setInstalled( '' );
		try {
			const result = await api.installPlugin( {
				repository,
				ref,
				subdirectory,
				confirm: isTrusted,
			} );
			const message = sprintf(
				/* translators: %s: plugin directory name. */
				__( 'The plugin "%s" is installed and active.', 'staticberg' ),
				result.slug
			);
			setInstalled( message );
			speak( message );
			setIsAdding( false );
			setRepository( '' );
			setRef( '' );
			setSubdirectory( '' );
			setIsTrusted( false );
			onInstalled();
		} catch ( caught ) {
			const reason = errorMessage(
				caught,
				__(
					'The server did not answer, so the plugin may or may not have been installed. Reload the page to check.',
					'staticberg'
				)
			);
			setError( reason );
			speak( reason, 'assertive' );
		} finally {
			setIsInstalling( false );
		}
	}

	return (
		<Card.Root>
			<Card.Content>
				<Stack direction="column" gap="md" align="flex-start">
					<h2>{ __( 'Plugins', 'staticberg' ) }</h2>
					<p>
						{ __(
							'A rebuild installs these plugins.',
							'staticberg'
						) }
					</p>
					<SupportNotice />
					{ plugins.length === 0 ? (
						<p>
							{ __(
								'No other plugins are active.',
								'staticberg'
							) }
						</p>
					) : (
						<dl className="staticberg-summary">
							{ plugins.map( ( plugin ) => (
								<PluginRow
									key={ plugin.name }
									plugin={ plugin }
								/>
							) ) }
						</dl>
					) }
					{ installed && (
						<div
							ref={ success }
							tabIndex={ -1 }
							className="staticberg-notice"
						>
							<Notice.Root intent="success">
								<Notice.Description>
									{ installed }
								</Notice.Description>
							</Notice.Root>
						</div>
					) }
					{ canInstall && ! isAdding && (
						<Button
							variant="secondary"
							onClick={ () => {
								setIsAdding( true );
								setInstalled( '' );
							} }
							__next40pxDefaultSize
						>
							{ __( 'Add a plugin from GitHub', 'staticberg' ) }
						</Button>
					) }
					{ isAdding && (
						<div className="staticberg-theme staticberg-plugin-form">
							<Stack
								direction="column"
								gap="md"
								align="flex-start"
							>
								<h3>
									{ __(
										'Add a plugin from GitHub',
										'staticberg'
									) }
								</h3>
								<p>
									{ __(
										'For WordPress.org plugins, use the Plugins screen. The repository must be public and hold the plugin ready to run: nothing is built after downloading it.',
										'staticberg'
									) }
								</p>
								<TextControl
									label={ __(
										'Repository URL',
										'staticberg'
									) }
									placeholder="https://github.com/owner/name"
									value={ repository }
									onChange={ setRepository }
									__next40pxDefaultSize
								/>
								<TextControl
									label={ __(
										'Tag or commit',
										'staticberg'
									) }
									help={ __(
										'A tag such as v1.2.0, or a full 40-character commit SHA.',
										'staticberg'
									) }
									value={ ref }
									onChange={ setRef }
									__next40pxDefaultSize
								/>
								<TextControl
									label={ __(
										'Folder in the repository (optional)',
										'staticberg'
									) }
									value={ subdirectory }
									onChange={ setSubdirectory }
									__next40pxDefaultSize
								/>
								<CheckboxControl
									label={ __(
										'I trust this code. It will run on this site and on builds from its source.',
										'staticberg'
									) }
									checked={ isTrusted }
									onChange={ setIsTrusted }
								/>
								{ error && (
									<Notice.Root
										intent="error"
										className="staticberg-notice"
									>
										<Notice.Description>
											{ error }
										</Notice.Description>
									</Notice.Root>
								) }
								<Stack direction="row" gap="sm">
									<Button
										variant="primary"
										onClick={ install }
										isBusy={ isInstalling }
										disabled={
											isInstalling ||
											! isTrusted ||
											! repository.trim() ||
											! ref.trim()
										}
										accessibleWhenDisabled
										__next40pxDefaultSize
									>
										{ __(
											'Install and activate',
											'staticberg'
										) }
									</Button>
									<Button
										variant="tertiary"
										onClick={ () => {
											setIsAdding( false );
											setError( '' );
										} }
										disabled={ isInstalling }
										accessibleWhenDisabled
										__next40pxDefaultSize
									>
										{ __( 'Cancel', 'staticberg' ) }
									</Button>
								</Stack>
							</Stack>
						</div>
					) }
				</Stack>
			</Card.Content>
		</Card.Root>
	);
}

/**
 * Says up front which plugins a static site can use, since a build cannot detect the others.
 */
function SupportNotice() {
	return (
		<Notice.Root intent="info" className="staticberg-notice">
			<Notice.Title>
				{ __( 'Which plugins work', 'staticberg' ) }
			</Notice.Title>
			{ /* A div, because the lines are stacked blocks, which a span may not hold. */ }
			<Notice.Description render={ <div /> }>
				<Stack direction="column" gap="sm">
					<span>
						{ __(
							'Use plugins that add blocks or change how pages look.',
							'staticberg'
						) }
					</span>
					<span>
						{ __(
							'Forms, carts, logins, and other features that need a server do not work on the published site. Staticberg does not check for this.',
							'staticberg'
						) }
					</span>
					<span>
						{ __(
							'Plugin settings, custom post types, custom fields, and database tables are not copied to rebuilds.',
							'staticberg'
						) }
					</span>
					<span>
						{ __(
							'Only plugins from WordPress.org or a public GitHub repository can be included. Others, such as paid plugins and single-file ones like Hello Dolly, are left out.',
							'staticberg'
						) }
					</span>
				</Stack>
			</Notice.Description>
		</Notice.Root>
	);
}

/**
 * Shows one active plugin and what a rebuild will install for it.
 *
 * @param props        Component properties.
 * @param props.plugin Active plugin.
 */
function PluginRow( { plugin }: { plugin: PluginState } ) {
	return (
		<>
			<dt>{ plugin.name }</dt>
			<dd>
				{ describePlugin( plugin ) }
				{ plugin.warning && (
					<p className="staticberg-warning">{ plugin.warning }</p>
				) }
			</dd>
		</>
	);
}

/**
 * Says where a plugin was recorded as coming from.
 *
 * @param plugin Active plugin.
 * @return Short description.
 */
function describePlugin( plugin: PluginState ): string {
	const { declaration } = plugin;
	if ( ! declaration ) {
		return __( 'Not included', 'staticberg' );
	}
	if ( declaration.source === 'wordpress.org' ) {
		return sprintf(
			/* translators: %s: version number. */
			__( 'WordPress.org, version %s', 'staticberg' ),
			declaration.version ?? ''
		);
	}
	const commit = ( declaration.commit ?? '' ).slice( 0, 7 );

	return sprintf(
		/* translators: 1: GitHub repository URL, 2: tag such as v1.2.0, or a short commit SHA. */
		__( '%1$s at %2$s', 'staticberg' ),
		declaration.repository ?? '',
		declaration.ref ? `${ declaration.ref } (${ commit })` : commit
	);
}
