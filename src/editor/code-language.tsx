/**
 * A language choice for core's code block.
 */
import { InspectorControls } from '@wordpress/block-editor';
import { PanelBody, SelectControl } from '@wordpress/components';
import { createHigherOrderComponent } from '@wordpress/compose';
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';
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
 * The part of a block's editing props the control uses.
 */
type EditProps = {
	name: string;
	attributes: { className?: string };
	setAttributes: ( attributes: { className?: string } ) => void;
};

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
						<InspectorControls>
							<PanelBody
								title={ __( 'Highlighting', 'staticberg' ) }
							>
								<SelectControl
									__next40pxDefaultSize
									label={ __( 'Language', 'staticberg' ) }
									help={ __(
										'The published block is highlighted and has a copy button.',
										'staticberg'
									) }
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
