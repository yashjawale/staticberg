/**
 * Downloads the site's portable source and explains how to publish it with GitHub Pages.
 */
import { Button, RadioControl, Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { speak } from '@wordpress/a11y';
import { __, sprintf } from '@wordpress/i18n';
import { Card, Stack } from '@wordpress/ui';
import { api, errorMessage } from '../../lib/api';
import type { ImportState, SourceState, ThemeRequest } from '../../types';
import { GitHubPages } from './github-pages';
import { GitHubReleaseFields } from './github-release-fields';
import { ImportCard } from '../shared/import-card';
import { Message } from '../shared/message';
import { Plugins } from './plugins';
import { SourceSummary } from './source-summary';

// An answer to where the theme comes from, before one is chosen.
type ThemeDraft = Omit< ThemeRequest, 'source' > & {
	source?: ThemeRequest[ 'source' ];
};

type Props = {
	destinationUrl: string;
	isGuideOpen: boolean;
	// Null until it is known.
	importState: ImportState | null;
	onImport: () => void;
};

export function Source( {
	destinationUrl,
	isGuideOpen,
	importState,
	onImport,
}: Props ) {
	const [ state, setState ] = useState< SourceState | null >( null );
	const [ error, setError ] = useState( '' );
	const [ isExporting, setIsExporting ] = useState( false );
	// Nothing is preselected: a wrong guess only shows when a rebuild installs other code.
	const [ theme, setTheme ] = useState< ThemeDraft >( {} );
	const [ isChanging, setIsChanging ] = useState( false );
	const isAsking = !! state && ( state.theme.needed || isChanging );

	useEffect( () => {
		api.source()
			.then( setState )
			.catch( () =>
				setError(
					__(
						'The source settings could not be loaded. Reload the page.',
						'staticberg'
					)
				)
			);
	}, [] );

	async function create(): Promise< void > {
		setIsExporting( true );
		setError( '' );
		try {
			const next = await api.createSource(
				isAsking && theme.source
					? { ...theme, source: theme.source }
					: undefined
			);
			setState( next );
			setIsChanging( false );
			speak(
				__( 'The site source is ready to download.', 'staticberg' )
			);
		} catch ( caught ) {
			setError(
				errorMessage(
					caught,
					__(
						'The source could not be created. A large site may take longer than the server allows; use "wp staticberg export" instead.',
						'staticberg'
					)
				)
			);
		} finally {
			setIsExporting( false );
		}
	}

	// Starts from the recorded answer, so only what differs has to be retyped.
	function change(): void {
		setTheme( state?.theme.recorded ?? {} );
		setIsChanging( true );
	}

	return (
		<>
			<Card.Root>
				<Card.Content>
					<Stack direction="column" gap="md" align="flex-start">
						<h2>{ __( 'Site source', 'staticberg' ) }</h2>
						<p>
							{ __(
								'Website files are the finished pages, for a web host. Site source is your content and design as editable files, to keep in Git and build from again.',
								'staticberg'
							) }
						</p>
						<dl className="staticberg-summary">
							<dt>{ __( 'Included', 'staticberg' ) }</dt>
							<dd>
								{ __(
									'Published posts and pages, categories and tags, the media they use, templates, styles, patterns, menus, fonts, site settings, and which theme and plugins to use.',
									'staticberg'
								) }
							</dd>
							<dt>{ __( 'Left out', 'staticberg' ) }</dt>
							<dd>
								{ __(
									'Drafts, private and password-protected content, comments, users, plugin settings and data, custom post types, unused media, and Markdown documentation files.',
									'staticberg'
								) }
							</dd>
						</dl>
						{ ! state && ! error && <Spinner /> }
						{ state?.theme.message && (
							<Message intent="warning">
								{ state.theme.message }
							</Message>
						) }
						{ state?.theme.recorded && ! isChanging && (
							<p>
								{ describeTheme(
									state.theme.name,
									state.theme.recorded
								) }{ ' ' }
								<Button variant="link" onClick={ change }>
									{ __(
										'Change where the theme comes from',
										'staticberg'
									) }
								</Button>
							</p>
						) }
						{ state && isAsking && (
							<ThemeFields
								name={ state.theme.name }
								theme={ theme }
								onChange={ setTheme }
							/>
						) }
						{ isChanging && (
							<Button
								variant="link"
								onClick={ () => setIsChanging( false ) }
							>
								{ __(
									'Keep the recorded answer',
									'staticberg'
								) }
							</Button>
						) }
						{ state && ! destinationUrl && (
							<Message intent="warning">
								{ __(
									'Save the website address under Settings first. The source records where the site is published, and GitHub builds the site for that address.',
									'staticberg'
								) }
							</Message>
						) }
						{ error && <Message intent="error">{ error }</Message> }
						{ state && (
							<Button
								variant="primary"
								onClick={ create }
								isBusy={ isExporting }
								disabled={
									isExporting ||
									! destinationUrl ||
									( isAsking && ! theme.source )
								}
								accessibleWhenDisabled
								__next40pxDefaultSize
							>
								{ __( 'Create source download', 'staticberg' ) }
							</Button>
						) }
						{ state?.download && (
							<SourceSummary
								download={ state.download }
								summary={ state.summary }
							/>
						) }
					</Stack>
				</Card.Content>
			</Card.Root>
			{ state && (
				<Plugins
					plugins={ state.plugins }
					canInstall={ state.canInstallPlugins }
					onInstalled={ () =>
						api.source().then( setState, () => {} )
					}
				/>
			) }
			{ state && (
				<GitHubPages
					destinationUrl={ destinationUrl }
					workflow={ state.workflow }
					defaultOpen={ isGuideOpen }
				/>
			) }
			{ importState && (
				<ImportCard
					heading={
						<h2>
							{ __( 'Load a site from source', 'staticberg' ) }
						</h2>
					}
					text={
						importState.available
							? __(
									'This WordPress site is empty, so you can load an existing site into it.',
									'staticberg'
								)
							: importState.reason
					}
					onImport={ importState.available ? onImport : undefined }
				/>
			) }
		</>
	);
}

/**
 * Says where the active theme was recorded as coming from.
 *
 * @param name     Active theme's name.
 * @param recorded Recorded answer.
 * @return Sentence to show.
 */
function describeTheme( name: string, recorded: ThemeRequest ): string {
	if ( recorded.source === 'github' ) {
		return sprintf(
			/* translators: 1: theme name, 2: GitHub repository URL, 3: release tag such as v1.2.0. */
			__(
				'The theme "%1$s" is recorded as coming from %2$s, release %3$s.',
				'staticberg'
			),
			name,
			recorded.repository ?? '',
			recorded.release ?? ''
		);
	}
	if ( recorded.source === 'local' ) {
		return sprintf(
			/* translators: %s: theme name. */
			__(
				'The source includes the files of the theme "%s".',
				'staticberg'
			),
			name
		);
	}

	return sprintf(
		/* translators: %s: theme name. */
		__(
			'The theme "%s" is recorded as coming from the WordPress.org theme directory.',
			'staticberg'
		),
		name
	);
}

/**
 * Asks where the active theme comes from, so a rebuild can install it.
 *
 * @param props          Component properties.
 * @param props.name     Active theme's name.
 * @param props.theme    Current answer.
 * @param props.onChange Receives a changed answer.
 */
function ThemeFields( {
	name,
	theme,
	onChange,
}: {
	name: string;
	theme: ThemeDraft;
	onChange: ( theme: ThemeDraft ) => void;
} ) {
	return (
		<div className="staticberg-theme">
			<RadioControl
				label={ sprintf(
					/* translators: %s: theme name. */
					__( 'Where does the theme "%s" come from?', 'staticberg' ),
					name
				) }
				help={ __(
					'A rebuild installs the theme from here. Your answer is remembered.',
					'staticberg'
				) }
				selected={ theme.source }
				options={ [
					{
						label: __(
							'The WordPress.org theme directory',
							'staticberg'
						),
						value: 'wordpress.org',
					},
					{
						label: __( 'A GitHub release', 'staticberg' ),
						value: 'github',
					},
					{
						label: __(
							'Neither: include its files in the source',
							'staticberg'
						),
						value: 'local',
					},
				] }
				onChange={ ( source ) =>
					onChange( {
						...theme,
						source: source as ThemeRequest[ 'source' ],
					} )
				}
			/>
			{ theme.source === 'github' && (
				<Stack direction="column" gap="md">
					<GitHubReleaseFields
						value={ theme }
						releaseHelp={ __(
							'The tag of the installed release, such as v1.2.0.',
							'staticberg'
						) }
						onChange={ ( change ) =>
							onChange( { ...theme, ...change } )
						}
					/>
				</Stack>
			) }
		</div>
	);
}
