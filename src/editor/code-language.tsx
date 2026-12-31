/**
 * A language choice for core's code block.
 */
import { InspectorControls } from '@wordpress/block-editor';
import { PanelBody, SelectControl } from '@wordpress/components';
import { createHigherOrderComponent } from '@wordpress/compose';
import { useEffect } from '@wordpress/element';
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';
import { highlightBlock } from './highlight';
import { getLanguage, setLanguage } from './language';

// Names of languages are not translated.
const LANGUAGES: [ string, string ][] = [
	[ 'bash', 'Bash' ],
	[ 'css', 'CSS' ],
	[ 'diff', 'Diff' ],
	[ 'dockerfile', 'Dockerfile' ],
	[ 'go', 'Go' ],
	[ 'html', 'HTML' ],
	[ 'java', 'Java' ],
	[ 'js', 'JavaScript' ],
	[ 'json', 'JSON' ],
	[ 'markdown', 'Markdown' ],
	[ 'php', 'PHP' ],
	[ 'python', 'Python' ],
	[ 'ruby', 'Ruby' ],
	[ 'rust', 'Rust' ],
	[ 'scss', 'SCSS' ],
	[ 'sql', 'SQL' ],
	[ 'toml', 'TOML' ],
	[ 'tsx', 'TSX' ],
	[ 'ts', 'TypeScript' ],
	[ 'xml', 'XML' ],
	[ 'yaml', 'YAML' ],
];

/**
 * Says what the chosen language does to the published block.
 *
 * @param language Language the block names, or an empty string.
 * @return The control's help text.
 */
function getHelp( language: string ): string {
	if ( ! language ) {
		return __(
			'No copy button. Choose a language, or Plain text for the button alone.',
			'staticberg'
		);
	}
	if ( language === 'text' ) {
		return __( 'The published block has a copy button.', 'staticberg' );
	}
	return __(
		'The published block is highlighted and has a copy button.',
		'staticberg'
	);
}

/**
 * The part of a block's editing props the control uses.
 */
type EditProps = {
	name: string;
	clientId: string;
	attributes: { className?: string };
	setAttributes: ( attributes: { className?: string } ) => void;
};

/**
 * Colors the block in the editor's canvas; renders nothing, so the canvas's layout is unaffected.
 *
 * @param props          Component props.
 * @param props.clientId Editor identifier of the block.
 * @param props.language Language the block names, or an empty string.
 * @return Nothing.
 */
function Highlighting( {
	clientId,
	language,
}: {
	clientId: string;
	language: string;
} ): null {
	useEffect( () => {
		if ( language ) {
			return highlightBlock( clientId, language );
		}
	}, [ clientId, language ] );
	return null;
}

/**
 * Adds the control beside a code block's other settings.
 */
export function registerCodeLanguage(): void {
	const withLanguage = createHigherOrderComponent(
		( BlockEdit: React.ComponentType< EditProps > ) =>
			function CodeLanguage( props: EditProps ) {
				if ( props.name !== 'core/code' ) {
					return <BlockEdit { ...props } />;
				}

				const { className } = props.attributes;
				const language = getLanguage( className );
				const options = [
					{ value: '', label: __( 'None', 'staticberg' ) },
					{ value: 'text', label: __( 'Plain text', 'staticberg' ) },
					...LANGUAGES.map( ( [ value, label ] ) => ( {
						value,
						label,
					} ) ),
				];
				// One written by hand or imported stays selectable.
				if ( ! options.some( ( option ) => option.value === language ) ) {
					options.push( { value: language, label: language } );
				}

				return (
					<>
						<BlockEdit { ...props } />
						<Highlighting
							clientId={ props.clientId }
							language={ language }
						/>
						<InspectorControls>
							<PanelBody
								title={ __( 'Highlighting', 'staticberg' ) }
							>
								<SelectControl
									__next40pxDefaultSize
									label={ __( 'Language', 'staticberg' ) }
									help={ getHelp( language ) }
									value={ language }
									options={ options }
									onChange={ ( value: string ) =>
										props.setAttributes( {
											className: setLanguage(
												className,
												value
											),
										} )
									}
								/>
							</PanelBody>
						</InspectorControls>
					</>
				);
			},
		'withStaticbergLanguage'
	);

	addFilter(
		'editor.BlockEdit',
		'staticberg/code-language',
		withLanguage
	);
}
