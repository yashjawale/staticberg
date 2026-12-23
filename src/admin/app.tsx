/**
 * The Staticberg admin screen.
 */
import { Spinner } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Notice, Stack, Tabs } from '@wordpress/ui';
import { FirstRun } from './components/first-run';
import { Overview } from './components/overview';
import { Settings } from './components/settings';
import { Source } from './components/source';
import { useBuild } from './use-build';
import type { BuildState } from './types';

/**
 * Names the state the overview is in.
 *
 * @param state Loaded state.
 * @return A key that changes when the screen is replaced by another.
 */
function viewOf( state: BuildState | null ): string {
	if ( ! state ) {
		return 'loading';
	}
	if ( state.job?.status === 'running' ) {
		return 'building';
	}

	return `${ state.job?.id ?? 'none' }:${ state.job?.status ?? '' }`;
}

export function App() {
	const { state, error, isStarting, start, cancel, saveSettings } =
		useBuild();
	const container = useRef< HTMLDivElement >( null );
	const view = viewOf( state );
	const [ tab, setTab ] = useState( 'overview' );
	const previousView = useRef( view );

	// Replacing a screen removes the button that was pressed; put focus on what took its place.
	useEffect( () => {
		const changed = previousView.current !== view;
		const wasLoading = previousView.current === 'loading';
		previousView.current = view;
		const { activeElement, body } = document;
		if ( changed && ! wasLoading && ( ! activeElement || activeElement === body ) ) {
			const heading = container.current?.querySelector( 'h2' );
			heading?.setAttribute( 'tabindex', '-1' );
			heading?.focus();
		}
	}, [ view ] );

	function content() {
		if ( ! state ) {
			return error ? null : <Spinner />;
		}
		const destinationUrl = state.settings.destinationUrl;
		// The first run asks one question; the tabs appear once there is something to move between.
		if ( tab === 'overview' && ! state.job && ! state.lastBuild ) {
			return (
				<FirstRun
					initialUrl={ destinationUrl }
					isStarting={ isStarting }
					onBuild={ start }
					onOpenSource={ () => setTab( 'source' ) }
				/>
			);
		}

		return (
			<Tabs.Root
				value={ tab }
				onValueChange={ ( value ) => setTab( String( value ) ) }
			>
				<Tabs.List>
					<Tabs.Tab value="overview">
						{ __( 'Overview', 'staticberg' ) }
					</Tabs.Tab>
					<Tabs.Tab value="source">
						{ __( 'Source', 'staticberg' ) }
					</Tabs.Tab>
					<Tabs.Tab value="settings">
						{ __( 'Settings', 'staticberg' ) }
					</Tabs.Tab>
				</Tabs.List>
				<Tabs.Panel value="overview" className="staticberg-panel">
					<Overview
						state={ state }
						isStarting={ isStarting }
						onBuild={ () => start() }
						onCancel={ cancel }
						onOpenSource={ () => setTab( 'source' ) }
					/>
				</Tabs.Panel>
				<Tabs.Panel value="source" className="staticberg-panel">
					<Source destinationUrl={ destinationUrl } />
				</Tabs.Panel>
				<Tabs.Panel value="settings" className="staticberg-panel">
					<Settings
						destinationUrl={ destinationUrl }
						onSave={ saveSettings }
					/>
				</Tabs.Panel>
			</Tabs.Root>
		);
	}

	return (
		<Stack
			direction="column"
			gap="lg"
			className="staticberg"
			ref={ container }
		>
			<h1>{ __( 'Staticberg', 'staticberg' ) }</h1>
			{ error && (
				<Notice.Root intent="error">
					<Notice.Description>{ error }</Notice.Description>
				</Notice.Root>
			) }
			{ content() }
		</Stack>
	);
}
