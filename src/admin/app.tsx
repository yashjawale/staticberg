/**
 * The Staticberg admin screen.
 */
import { Spinner } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Notice, Stack, Tabs } from '@wordpress/ui';
import { api } from './api';
import { IMPORT_CHECK_MS } from './follow-import';
import { FirstRun } from './components/first-run';
import { ImportSource } from './components/import-source';
import { Overview } from './components/overview';
import { Settings } from './components/settings';
import { Source } from './components/source';
import { PluginUpdates } from './components/plugin-updates';
import { ThemeUpdate } from './components/theme-update';
import { useBuild } from './use-build';
import type { BuildState, ImportState } from './types';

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
	const {
		state,
		error,
		clearError,
		isStarting,
		start,
		cancel,
		saveSettings,
		refresh,
	} = useBuild();
	const container = useRef< HTMLDivElement >( null );
	const view = viewOf( state );
	const [ tab, setTab ] = useState( 'overview' );
	const [ isGuideOpen, setIsGuideOpen ] = useState( false );
	const [ importState, setImportState ] = useState< ImportState | null >(
		null
	);
	const [ isImporting, setIsImporting ] = useState( false );
	const [ importChecks, setImportChecks ] = useState( 0 );
	const previousView = useRef( view );

	// Replacing a screen removes the button that was pressed; put focus on what took its place.
	useEffect( () => {
		const changed = previousView.current !== view;
		const wasLoading = previousView.current === 'loading';
		previousView.current = view;
		const { activeElement, body } = document;
		if (
			changed &&
			! wasLoading &&
			( ! activeElement || activeElement === body )
		) {
			const heading = container.current?.querySelector( 'h2' );
			heading?.setAttribute( 'tabindex', '-1' );
			heading?.focus();
		}
	}, [ view ] );

	// Whether import is possible changes with the site's content, and while a build runs.
	useEffect( () => {
		if ( isImporting ) {
			return;
		}
		api.importState()
			.then( setImportState )
			.catch( () =>
				setImportState( {
					available: false,
					reason: __(
						'Whether this site can take an import could not be checked. Reload the page.',
						'staticberg'
					),
					sampleContent: false,
					maxUploadBytes: 0,
					import: null,
				} )
			);
	}, [ view, isImporting, importChecks ] );

	// An import that began before this page was loaded finishes without telling it, so look again.
	const importStatus = importState?.import?.status;
	const isImportNews =
		importStatus === 'running' || !! importState?.import?.partial;
	useEffect( () => {
		if ( isImporting || importStatus !== 'running' ) {
			return;
		}
		const timer = setTimeout(
			() => setImportChecks( ( checks ) => checks + 1 ),
			IMPORT_CHECK_MS
		);

		return () => clearTimeout( timer );
	}, [ importState, importStatus, isImporting ] );

	// An error answers what was done on one tab, so it does not follow to another.
	function openTab( value: string ): void {
		clearError();
		setIsGuideOpen( false );
		setTab( value );
	}

	function content() {
		if ( ! state ) {
			return error ? null : <Spinner />;
		}
		if ( isImporting && importState ) {
			return (
				<ImportSource
					state={ importState }
					onClose={ () => setIsImporting( false ) }
				/>
			);
		}
		const destinationUrl = state.settings.destinationUrl;
		// The first run asks one question; the tabs appear once there is something to move between.
		if ( tab === 'overview' && ! state.job && ! state.lastBuild ) {
			return (
				<FirstRun
					initialUrl={ destinationUrl }
					search={ state.settings.search }
					searchAvailable={ state.settings.searchAvailable }
					onSave={ saveSettings }
					isStarting={ isStarting }
					onBuild={ start }
					onEdit={ clearError }
					onOpenSource={ () => {
						openTab( 'source' );
						setIsGuideOpen( true );
					} }
					onImport={
						importState?.available
							? () => setIsImporting( true )
							: undefined
					}
					importNotice={
						isImportNews ? importState?.reason : undefined
					}
				/>
			);
		}

		return (
			<Tabs.Root
				value={ tab }
				onValueChange={ ( value ) => openTab( String( value ) ) }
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
						onOpenSource={ () => openTab( 'source' ) }
					/>
				</Tabs.Panel>
				<Tabs.Panel value="source" className="staticberg-panel">
					<Source
						destinationUrl={ destinationUrl }
						isGuideOpen={ isGuideOpen }
						importState={ importState }
						onImport={ () => setIsImporting( true ) }
					/>
				</Tabs.Panel>
				<Tabs.Panel value="settings" className="staticberg-panel">
					<Settings
						destinationUrl={ destinationUrl }
						search={ state.settings.search }
						searchAvailable={ state.settings.searchAvailable }
						onSave={ saveSettings }
						onEdit={ clearError }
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
			{ state && tab === 'overview' && ! isImporting && (
				<>
					<ThemeUpdate
						isBuilding={ state.job?.status === 'running' }
						onUpdated={ refresh }
					/>
					<PluginUpdates
						isBuilding={ state.job?.status === 'running' }
						onUpdated={ refresh }
					/>
				</>
			) }
			{ content() }
		</Stack>
	);
}
