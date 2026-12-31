/**
 * Downloads the site's portable source and explains how to publish it with GitHub Pages.
 */
import { Button, Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { Card, Stack } from '@wordpress/ui';
import { useSource } from '../../hooks/use-source';
import type { ImportState, ThemeRequest } from '../../types';
import { GitHubPages } from './github-pages';
import { ImportCard } from '../shared/import-card';
import { Message } from '../shared/message';
import { Plugins } from './plugins';
import { SourceSummary } from './source-summary';
import { ThemeFields } from './theme-fields';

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
	const {
		source,
		error,
		isExporting,
		theme,
		isChanging,
		isAsking,
		create,
		reload,
		answerTheme,
		changeTheme,
		keepTheme,
	} = useSource();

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
									'Published posts, pages, and custom post type items, their categories, tags, and other terms, the media they use, templates, styles, patterns, menus, fonts, site settings, and which theme and plugins to use.',
									'staticberg'
								) }
							</dd>
							<dt>{ __( 'Left out', 'staticberg' ) }</dt>
							<dd>
								{ __(
									'Drafts, private and password-protected content, comments, users, custom fields, plugin settings and data, unused media, and Markdown documentation files.',
									'staticberg'
								) }
							</dd>
						</dl>
						{ ! source && ! error && <Spinner /> }
						{ source?.theme.message && (
							<Message intent="warning">
								{ source.theme.message }
							</Message>
						) }
						{ source?.theme.recorded && ! isChanging && (
							<p>
								{ describeTheme(
									source.theme.name,
									source.theme.recorded
								) }{ ' ' }
								<Button variant="link" onClick={ changeTheme }>
									{ __(
										'Change where the theme comes from',
										'staticberg'
									) }
								</Button>
							</p>
						) }
						{ source && isAsking && (
							<ThemeFields
								name={ source.theme.name }
								theme={ theme }
								onChange={ answerTheme }
							/>
						) }
						{ isChanging && (
							<Button variant="link" onClick={ keepTheme }>
								{ __(
									'Keep the recorded answer',
									'staticberg'
								) }
							</Button>
						) }
						{ source && ! destinationUrl && (
							<Message intent="warning">
								{ __(
									'Save the website address under Settings first. The source records where the site is published, and GitHub builds the site for that address.',
									'staticberg'
								) }
							</Message>
						) }
						{ error && <Message intent="error">{ error }</Message> }
						{ source && (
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
						{ source?.download && (
							<SourceSummary
								download={ source.download }
								summary={ source.summary }
							/>
						) }
					</Stack>
				</Card.Content>
			</Card.Root>
			{ source && (
				<Plugins
					plugins={ source.plugins }
					canInstall={ source.canInstallPlugins }
					onInstalled={ reload }
				/>
			) }
			{ source && (
				<GitHubPages
					destinationUrl={ destinationUrl }
					workflow={ source.workflow }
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
