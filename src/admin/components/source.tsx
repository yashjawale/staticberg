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
import { SourceSummary } from './source-summary';

type Props = {
	destinationUrl: string;
	// Null until it is known.
	importState: ImportState | null;
	onImport: () => void;
};

export function Source( { destinationUrl, importState, onImport }: Props ) {
	const [ state, setState ] = useState< SourceState | null >( null );
	const [ error, setError ] = useState( '' );
	const [ isExporting, setIsExporting ] = useState( false );
	const [ theme, setTheme ] = useState< ThemeRequest >( {
		source: 'wordpress.org',
	} );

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
				state?.theme.needed ? theme : undefined
			);
			setState( next );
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
									'Published posts and pages, categories and tags, the media they use, templates, styles, patterns, menus, fonts, site settings, and which theme to use.',
									'staticberg'
								) }
							</dd>
							<dt>{ __( 'Left out', 'staticberg' ) }</dt>
							<dd>
								{ __(
									'Drafts, private and password-protected content, comments, users, plugins and their data, custom post types, unused media, and Markdown documentation files.',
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
						{ state?.theme.needed && (
							<ThemeFields
								name={ state.theme.name }
								theme={ theme }
								onChange={ setTheme }
							/>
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
								disabled={ isExporting }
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
				<GitHubPages
					destinationUrl={ destinationUrl }
					workflow={ state.workflow }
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
	theme: ThemeRequest;
	onChange: ( theme: ThemeRequest ) => void;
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
					'A rebuild installs the theme from here. This is asked once.',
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
