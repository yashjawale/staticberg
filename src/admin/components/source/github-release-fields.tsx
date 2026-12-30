/**
 * Asks which GitHub release a theme or plugin comes from.
 */
import { TextControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

export type GitHubRelease = {
	repository?: string;
	release?: string;
	asset?: string;
};

type Props = {
	value: GitHubRelease;
	// Says which release is meant, in words that fit the screen.
	releaseHelp: string;
	// Receives only the field that changed.
	onChange: ( change: GitHubRelease ) => void;
};

/**
 * Three fields that together name one ZIP on GitHub.
 *
 * @param props             Component props.
 * @param props.value       Current answers.
 * @param props.releaseHelp Which release is meant.
 * @param props.onChange    Receives a changed answer.
 * @return The fields, for a stack that spaces them.
 */
export function GitHubReleaseFields( { value, releaseHelp, onChange }: Props ) {
	return (
		<>
			<TextControl
				label={ __( 'Repository URL', 'staticberg' ) }
				placeholder="https://github.com/owner/name"
				value={ value.repository ?? '' }
				onChange={ ( repository ) => onChange( { repository } ) }
				__next40pxDefaultSize
			/>
			<TextControl
				label={ __( 'Release', 'staticberg' ) }
				help={ releaseHelp }
				value={ value.release ?? '' }
				onChange={ ( release ) => onChange( { release } ) }
				__next40pxDefaultSize
			/>
			<TextControl
				label={ __( 'ZIP file name (optional)', 'staticberg' ) }
				help={ __(
					'Needed only when the release has several.',
					'staticberg'
				) }
				value={ value.asset ?? '' }
				onChange={ ( asset ) => onChange( { asset } ) }
				__next40pxDefaultSize
			/>
		</>
	);
}
