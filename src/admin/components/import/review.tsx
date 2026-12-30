/**
 * The checked upload: what it holds, and the consent each change needs.
 */
import { Button, CheckboxControl, Spinner } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { describeCounts } from '../../lib/describe-counts';
import type { Busy, Consent } from '../../reducers/import';
import type { ImportUpload } from '../../types';
import { Message } from '../shared/message';

type ReviewProps = {
	upload: ImportUpload;
	busy: Busy;
	isBroken: boolean;
	consent: Consent;
	// Receives only the answer that changed.
	onConsent: ( change: Partial< Consent > ) => void;
	onImport: () => void;
};

/**
 * Shows what an upload holds and asks for each change it needs consent for.
 *
 * @param props           Component properties.
 * @param props.upload    Checked upload.
 * @param props.busy      Step in progress, or an empty string.
 * @param props.isBroken  Whether an import already stopped partway.
 * @param props.consent   What has been agreed to.
 * @param props.onConsent Receives a changed answer.
 * @param props.onImport  Starts the import.
 */
export function Review( {
	upload,
	busy,
	isBroken,
	consent,
	onConsent,
	onImport,
}: ReviewProps ) {
	const { theme, plugins, sampleContent } = upload;
	const isBusy = busy !== '';
	const pluginChanges = plugins.filter(
		( plugin ) => plugin.change !== 'none'
	);
	const isConfirmed =
		( ! sampleContent || consent.removeSample ) &&
		( theme.change === 'none' || consent.theme ) &&
		( pluginChanges.length === 0 || consent.plugins );

	return (
		<>
			<dl className="staticberg-summary">
				<dt>{ __( 'Site', 'staticberg' ) }</dt>
				<dd>{ upload.title }</dd>
				<dt>{ __( 'Contents', 'staticberg' ) }</dt>
				<dd>{ describeCounts( upload.counts ).join( ', ' ) }</dd>
				<dt>{ __( 'Theme', 'staticberg' ) }</dt>
				<dd>{ theme.slug }</dd>
				{ plugins.length > 0 && (
					<>
						<dt>{ __( 'Plugins', 'staticberg' ) }</dt>
						<dd>
							{ plugins
								.map( ( plugin ) => plugin.slug )
								.join( ', ' ) }
						</dd>
					</>
				) }
				{ upload.destination && (
					<>
						<dt>{ __( 'Website address', 'staticberg' ) }</dt>
						<dd>
							{ upload.replaces
								? sprintf(
										/* translators: 1: the address the source records, 2: the address saved in this site's settings, which it replaces. */
										__(
											'%1$s (replaces the saved address %2$s)',
											'staticberg'
										),
										upload.destination,
										upload.replaces
									)
								: upload.destination }
						</dd>
					</>
				) }
			</dl>
			<Message intent="warning">
				{ __(
					'An import cannot be undone. If it fails partway, this WordPress site has to be reset before trying again.',
					'staticberg'
				) }
			</Message>
			{ sampleContent && (
				<CheckboxControl
					label={ __(
						'Delete the sample content WordPress created (Hello world!, Sample Page, Privacy Policy)',
						'staticberg'
					) }
					checked={ consent.removeSample }
					onChange={ ( removeSample ) =>
						onConsent( { removeSample } )
					}
					disabled={ isBusy }
				/>
			) }
			{ theme.change !== 'none' && (
				<CheckboxControl
					label={ themeConsent( theme ) }
					help={
						theme.change === 'install'
							? __(
									'Theme code runs on this site, so tick this only if you trust where it comes from.',
									'staticberg'
								)
							: undefined
					}
					checked={ consent.theme }
					onChange={ ( agreed ) => onConsent( { theme: agreed } ) }
					disabled={ isBusy }
				/>
			) }
			{ pluginChanges.length > 0 && (
				<>
					<CheckboxControl
						label={ sprintf(
							/* translators: %d: number of plugins. */
							_n(
								'Install and activate %d plugin',
								'Install and activate %d plugins',
								pluginChanges.length,
								'staticberg'
							),
							pluginChanges.length
						) }
						help={ __(
							'Plugin code runs on this site, so tick this only if you trust where it comes from.',
							'staticberg'
						) }
						checked={ consent.plugins }
						onChange={ ( agreed ) =>
							onConsent( { plugins: agreed } )
						}
						disabled={ isBusy }
					/>
					<ul className="staticberg-plugins">
						{ pluginChanges.map( ( plugin ) => (
							<li key={ plugin.slug }>{ plugin.origin }</li>
						) ) }
					</ul>
				</>
			) }
			{ ( busy === 'theme' ||
				busy === 'content' ||
				busy === 'checking' ) && (
				<p>
					<Spinner />
					{ progressText( busy ) }
				</p>
			) }
			{ ! isBroken && (
				<Button
					variant="primary"
					onClick={ onImport }
					isBusy={ isBusy }
					disabled={ isBusy || ! isConfirmed }
					accessibleWhenDisabled
					__next40pxDefaultSize
				>
					{ __( 'Import', 'staticberg' ) }
				</Button>
			) }
		</>
	);
}

/**
 * Words what the running step is doing.
 *
 * @param busy Step in progress.
 * @return Text shown beside the spinner.
 */
function progressText( busy: 'theme' | 'content' | 'checking' ): string {
	if ( busy === 'theme' ) {
		return __(
			'Preparing the theme and plugins. Keep this page open.',
			'staticberg'
		);
	}
	if ( busy === 'content' ) {
		return __(
			'Importing your content. Keep this page open.',
			'staticberg'
		);
	}

	return __(
		'The server did not answer in time. Checking whether the import finished.',
		'staticberg'
	);
}

/**
 * Words what agreeing to the theme change means.
 *
 * @param theme Theme of the upload.
 * @return Checkbox label.
 */
function themeConsent( theme: ImportUpload[ 'theme' ] ): string {
	if ( theme.change === 'activate' ) {
		return sprintf(
			/* translators: %s: theme directory name. */
			__( 'Activate the installed theme "%s"', 'staticberg' ),
			theme.slug
		);
	}
	if ( theme.origin === '' ) {
		return sprintf(
			/* translators: %s: theme directory name. */
			__(
				'Install and activate the theme "%s" from the files in this ZIP',
				'staticberg'
			),
			theme.slug
		);
	}

	return sprintf(
		/* translators: 1: theme directory name, 2: download URL. */
		__( 'Install and activate the theme "%1$s" from %2$s', 'staticberg' ),
		theme.slug,
		theme.origin
	);
}
