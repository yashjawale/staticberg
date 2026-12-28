/**
 * Downloads the site's portable source and explains how to publish it with GitHub Pages.
 */
import {
	Button,
	RadioControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { speak } from '@wordpress/a11y';
import { __, sprintf } from '@wordpress/i18n';
import { Card, Notice, Stack } from '@wordpress/ui';
import { api, errorMessage } from '../api';
import type { ImportState, SourceState, ThemeRequest } from '../types';
import { GitHubPages } from './github-pages';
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
							<Notice.Root intent="warning" className="staticberg-notice">
								<Notice.Description>
									{ state.theme.message }
								</Notice.Description>
							</Notice.Root>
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
							<Notice.Root
								intent="warning"
								className="staticberg-notice"
							>
								<Notice.Description>
									{ __(
										'Save the website address under Settings first. The source records where the site is published, and GitHub builds the site for that address.',
										'staticberg'
									) }
								</Notice.Description>
							</Notice.Root>
						) }
						{ error && (
							<Notice.Root intent="error" className="staticberg-notice">
								<Notice.Description>
									{ error }
								</Notice.Description>
							</Notice.Root>
						) }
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
				<Card.Root>
					<Card.Content>
						<Stack direction="column" gap="md" align="flex-start">
							<h2>
								{ __(
									'Load a site from source',
									'staticberg'
								) }
							</h2>
							{ importState.available ? (
								<>
									<p>
										{ __(
											'This WordPress site is empty, so you can load an existing site into it.',
											'staticberg'
										) }
									</p>
									<Button
										variant="secondary"
										onClick={ onImport }
										__next40pxDefaultSize
									>
										{ __(
											'Start from existing source',
											'staticberg'
										) }
									</Button>
								</>
							) : (
								<p>{ importState.reason }</p>
							) }
						</Stack>
					</Card.Content>
				</Card.Root>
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
	if ( recorded.source === 'git' && recorded.ref ) {
		return sprintf(
			/* translators: 1: theme name, 2: GitHub repository URL, 3: tag such as v1.2.0, 4: short commit SHA. */
			__(
				'The theme "%1$s" is recorded as coming from %2$s, tag %3$s (commit %4$s).',
				'staticberg'
			),
			name,
			recorded.repository ?? '',
			recorded.ref,
			( recorded.commit ?? '' ).slice( 0, 7 )
		);
	}
	if ( recorded.source === 'git' ) {
		return sprintf(
			/* translators: 1: theme name, 2: GitHub repository URL, 3: short commit SHA. */
			__(
				'The theme "%1$s" is recorded as coming from %2$s, commit %3$s.',
				'staticberg'
			),
			name,
			recorded.repository ?? '',
			( recorded.commit ?? '' ).slice( 0, 7 )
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
						label: __( 'A GitHub repository', 'staticberg' ),
						value: 'git',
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
			{ theme.source === 'git' && (
				<Stack direction="column" gap="md">
					<TextControl
						label={ __( 'Repository URL', 'staticberg' ) }
						placeholder="https://github.com/owner/name"
						value={ theme.repository ?? '' }
						onChange={ ( repository ) =>
							onChange( { ...theme, repository } )
						}
						__next40pxDefaultSize
					/>
					<TextControl
						label={ __( 'Commit SHA', 'staticberg' ) }
						help={ __(
							'The full 40 characters of the installed version.',
							'staticberg'
						) }
						value={ theme.commit ?? '' }
						onChange={ ( commit ) =>
							onChange( { ...theme, commit } )
						}
						__next40pxDefaultSize
					/>
					<TextControl
						label={ __(
							'Folder in the repository (optional)',
							'staticberg'
						) }
						value={ theme.subdirectory ?? '' }
						onChange={ ( subdirectory ) =>
							onChange( { ...theme, subdirectory } )
						}
						__next40pxDefaultSize
					/>
				</Stack>
			) }
		</div>
	);
}
