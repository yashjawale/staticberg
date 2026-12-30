/**
 * What the tests of the admin screen share: fixed REST answers and the set-up around each test.
 */
import { cleanup } from '@testing-library/react';
import { afterEach, beforeEach, vi } from 'vitest';
import { api } from './api';
import type {
	BuildState,
	ImportState,
	ImportUpload,
	Job,
	LastBuild,
	SourceState,
} from './types';

export const job: Job = {
	id: 'a',
	status: 'running',
	stage: 'render',
	done: 1,
	total: 4,
	current: '/about/',
	destinationUrl: 'https://example.com/blog/',
	startedAt: 1700000000,
	updatedAt: 1700000000,
	message: '',
	problems: [],
};
export const lastBuild: LastBuild = {
	id: 'b',
	destinationUrl: 'https://example.com/blog/',
	startedAt: 1700000000,
	finishedAt: 1700000100,
	pageCount: 4,
	bytes: 2 * 1024 * 1024,
	routes: [],
	warnings: [],
	problems: [],
	downloadUrl: 'https://example.com/download',
	changes: { total: 0, items: [] },
};
export const settings = (
	destinationUrl: string,
	overrides: Partial< BuildState[ 'settings' ] > = {}
): BuildState[ 'settings' ] => ( {
	destinationUrl,
	search: false,
	searchAvailable: true,
	...overrides,
} );
export const state = (
	overrides: Partial< BuildState > = {}
): BuildState => ( {
	job: null,
	lastBuild: null,
	runsInBackground: true,
	settings: settings( overrides.lastBuild ? lastBuild.destinationUrl : '' ),
	...overrides,
} );

export const importState = (
	overrides: Partial< ImportState > = {}
): ImportState => ( {
	available: false,
	reason: 'This site already has content.',
	sampleContent: false,
	maxUploadBytes: 8 * 1024 * 1024,
	import: null,
	...overrides,
} );
export const upload: ImportUpload = {
	id: 'abc',
	title: 'Old site',
	destination: 'https://old.example/site/',
	replaces: '',
	counts: {
		posts: 2,
		pages: 1,
		categories: 0,
		tags: 0,
		media: 0,
		templates: 0,
		parts: 0,
		patterns: 0,
		menus: 0,
		fonts: 0,
		documents: 0,
	},
	theme: {
		slug: 'mytheme',
		origin: 'https://example.com/mytheme.zip',
		change: 'install',
	},
	plugins: [],
	sampleContent: true,
};

export const noThemeUpdate = { update: null, error: '', canUpdate: true };
export const themeUpdate = {
	update: {
		name: 'Ollie',
		current: 'v1.2.0',
		latest: 'v1.3.0',
		asset: 'theme.zip',
		assetId: 7,
		repository: 'https://github.com/example/theme',
	},
	error: '',
	canUpdate: true,
};

/**
 * Builds the answer about the site's source, for a theme that needs no question.
 *
 * @param overrides Fields that differ.
 * @return Source state.
 */
export const sourceState = (
	overrides: Partial< SourceState > = {}
): SourceState => ( {
	theme: {
		name: 'Field Theme',
		needed: false,
		message: '',
		recorded: null,
	},
	plugins: [],
	canInstallPlugins: true,
	workflow: 'name: Staticberg site',
	download: null,
	summary: null,
	...overrides,
} );

/**
 * Resets the mocks around each test. A test file calls this once, and mocks './api' and '@wordpress/a11y' itself,
 * because Vitest only honours a mock in the file it is written in.
 */
export function setUpScreen(): void {
	beforeEach( () => {
		// The tabs measure themselves; jsdom has no layout to measure.
		vi.stubGlobal(
			'ResizeObserver',
			class {
				observe() {}
				unobserve() {}
				disconnect() {}
			}
		);
		vi.mocked( api.advance ).mockReturnValue( new Promise( () => {} ) );
		vi.mocked( api.importState ).mockResolvedValue( importState() );
		vi.mocked( api.themeUpdate ).mockResolvedValue( noThemeUpdate );
		vi.mocked( api.pluginUpdates ).mockResolvedValue( {
			updates: [],
			error: '',
			canUpdate: true,
		} );
	} );
	afterEach( () => {
		cleanup();
		vi.useRealTimers();
		vi.resetAllMocks();
	} );
}
