/**
 * The search opt-in, offered before the first build and on the Settings tab.
 */
import { ToggleControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { Notice, Stack } from '@wordpress/ui';

type Props = {
	search: boolean;
	searchAvailable: boolean;
	isSaving: boolean;
	// Says what turning it on does, in words that fit the screen.
	help: string;
	onChange: ( checked: boolean ) => void;
};

/**
 * A toggle for search, with a notice while this server cannot index.
 *
 * @param props                 Component props.
 * @param props.search          Whether search is on.
 * @param props.searchAvailable Whether this server can index.
 * @param props.isSaving        Whether the choice is being saved.
 * @param props.help            What turning it on does.
 * @param props.onChange        Called with the new choice.
 * @return The control.
 */
export function SearchSetting( {
	search,
	searchAvailable,
	isSaving,
	help,
	onChange,
}: Props ) {
	return (
		<Stack direction="column" gap="md">
			<ToggleControl
				label={ __( 'Search on the static site', 'staticberg' ) }
				help={ help }
				checked={ search }
				disabled={ isSaving }
				onChange={ onChange }
			/>
			{ ! searchAvailable && (
				<Notice.Root
					intent={ search ? 'warning' : 'info' }
					className="staticberg-notice"
				>
					<Notice.Description>
						{ __(
							'Pagefind was not found on this server, so a build here with search on fails. Install Pagefind, and if it is not on the server’s PATH, set STATICBERG_PAGEFIND in wp-config.php. GitHub Actions builds include it.',
							'staticberg'
						) }
					</Notice.Description>
				</Notice.Root>
			) }
		</Stack>
	);
}
