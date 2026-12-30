/**
 * The button that starts a build.
 */
import { Button } from '@wordpress/components';

type Props = {
	label: string;
	variant?: 'primary' | 'secondary';
	isStarting: boolean;
	onBuild: () => void;
};

/**
 * Starts a build, and stays focusable while one is being started.
 *
 * @param props            Component props.
 * @param props.label      Translated label.
 * @param props.variant    How much the button stands out.
 * @param props.isStarting Whether a build is being started.
 * @param props.onBuild    Starts the build.
 * @return The button.
 */
export function BuildButton( {
	label,
	variant = 'primary',
	isStarting,
	onBuild,
}: Props ) {
	return (
		<Button
			variant={ variant }
			onClick={ onBuild }
			isBusy={ isStarting }
			disabled={ isStarting }
			accessibleWhenDisabled
			__next40pxDefaultSize
		>
			{ label }
		</Button>
	);
}
