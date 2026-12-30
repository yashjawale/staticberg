/**
 * The question of where the active theme comes from.
 */
import { RadioControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { Stack } from '@wordpress/ui';
import type { ThemeDraft } from '../../reducers/source';
import type { ThemeRequest } from '../../types';
import { GitHubReleaseFields } from './github-release-fields';

/**
 * Asks where the active theme comes from, so a rebuild can install it.
 *
 * @param props          Component properties.
 * @param props.name     Active theme's name.
 * @param props.theme    Current answer.
 * @param props.onChange Receives a changed answer.
 */
export function ThemeFields( {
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
