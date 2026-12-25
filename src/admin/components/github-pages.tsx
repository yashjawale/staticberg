/**
 * The steps that publish the site source with GitHub Pages.
 */
import { Button, Dashicon, TextareaControl } from '@wordpress/components';
import { speak } from '@wordpress/a11y';
import {
	createInterpolateElement,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { CollapsibleCard, Stack } from '@wordpress/ui';
import type { MouseEvent } from 'react';

// How long the confirmation of a copy stays on screen.
const COPIED_MS = 4000;

type Props = {
	destinationUrl: string;
	workflow: string;
	// Set when the person asked for the guide, so it is not handed to them closed.
	defaultOpen: boolean;
};

export function GitHubPages( {
	destinationUrl,
	workflow,
	defaultOpen,
}: Props ) {
	// Counted rather than a flag, so that copying again starts the time over. 0 hides the confirmation.
	const [ copies, setCopies ] = useState( 0 );
	const workflowRef = useRef< HTMLTextAreaElement >( null );
	useEffect( () => {
		if ( ! copies ) {
			return;
		}
		const timer = setTimeout( () => setCopies( 0 ), COPIED_MS );

		return () => clearTimeout( timer );
	}, [ copies ] );

	// The older copy command, because WordPress Playground's frame is refused the Clipboard API.
	function copyWorkflow( {
		currentTarget,
	}: MouseEvent< HTMLButtonElement > ): void {
		workflowRef.current?.select();
		// If it is refused, the text stays selected to copy by hand.
		if ( document.execCommand( 'copy' ) ) {
			currentTarget.focus();
			setCopies( ( count ) => count + 1 );
			speak( __( 'Workflow copied.', 'staticberg' ) );
		}
	}
	const code = <code />;

	return (
		<CollapsibleCard.Root defaultOpen={ defaultOpen }>
			<CollapsibleCard.Header
				className="staticberg-card-title"
				render={ <h2 /> }
			>
				{ __( 'Set up GitHub Pages', 'staticberg' ) }
			</CollapsibleCard.Header>
			<CollapsibleCard.Content>
				<Stack direction="column" gap="md">
					<p>
						{ __(
							'GitHub builds and publishes the site from its source. Staticberg does not connect to GitHub; you do these steps there.',
							'staticberg'
						) }
					</p>
					<ol className="staticberg-guide">
						<li>
							{ createInterpolateElement(
								__(
									'Create a repository and put the contents of the site source ZIP at its top level, including the hidden <code>.staticberg</code> folder.',
									'staticberg'
								),
								{ code }
							) }
						</li>
						<li>
							{ createInterpolateElement(
								__(
									'Add the workflow file below as <code>.github/workflows/staticberg.yml</code>.',
									'staticberg'
								),
								{ code }
							) }
						</li>
						<li>
							{ __(
								'In the repository’s Settings > Pages, set Source to GitHub Actions.',
								'staticberg'
							) }
						</li>
						<li>
							{ destinationUrl ? (
								<>
									{ createInterpolateElement(
										__(
											'In Settings > Secrets and variables > Actions > Variables, set <code>STATICBERG_DESTINATION</code> to this address:',
											'staticberg'
										),
										{ code }
									) }{ ' ' }
									<code>{ destinationUrl }</code>
								</>
							) : (
								__(
									'Save the website address under Settings here first, so this guide can say what to set on GitHub.',
									'staticberg'
								)
							) }
						</li>
						<li>
							{ createInterpolateElement(
								__(
									'Push to the <code>main</code> branch. The Actions tab shows the build; it publishes only if the checks pass.',
									'staticberg'
								),
								{ code }
							) }
						</li>
					</ol>
					{ workflow && (
						<>
							<TextareaControl
								ref={ workflowRef }
								label={ __( 'Workflow file', 'staticberg' ) }
								value={ workflow }
								onChange={ () => {} }
								readOnly
								rows={ 10 }
								className="staticberg-workflow"
							/>
							<Stack direction="row" gap="sm" wrap="wrap">
								<Button
									variant="secondary"
									onClick={ copyWorkflow }
									__next40pxDefaultSize
								>
									{ __( 'Copy workflow', 'staticberg' ) }
								</Button>
								<Button
									variant="tertiary"
									href={ `data:text/yaml;charset=utf-8,${ encodeURIComponent(
										workflow
									) }` }
									download="staticberg.yml"
									__next40pxDefaultSize
								>
									{ __(
										'Download workflow file',
										'staticberg'
									) }
								</Button>
								{ /* After the buttons, so that neither moves when it appears. */ }
								{ copies > 0 && (
									<span className="staticberg-copied">
										<Dashicon icon="yes-alt" />
										{ __(
											'Workflow copied.',
											'staticberg'
										) }
									</span>
								) }
							</Stack>
						</>
					) }
				</Stack>
			</CollapsibleCard.Content>
		</CollapsibleCard.Root>
	);
}
