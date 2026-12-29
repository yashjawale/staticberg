/**
 * Shapes of the Staticberg REST responses.
 */

export type Problem = {
	category: 'must_fix' | 'unsupported' | 'adjusted';
	code: string;
	target: string;
	title: string;
	detail: string;
	pages: string[];
	pageCount: number;
	editUrl: string;
	editLabel: string;
	note: string;
};

export type Job = {
	id: string;
	status: 'running' | 'succeeded' | 'failed' | 'cancelled';
	stage: 'discover' | 'render' | 'validate' | 'package';
	done: number;
	total: number;
	current: string;
	destinationUrl: string;
	startedAt: number;
	updatedAt: number;
	cancelRequested?: boolean;
	message: string;
	problems: Problem[];
};

export type LastBuild = {
	id: string;
	destinationUrl: string;
	startedAt: number;
	finishedAt: number;
	pageCount: number;
	bytes: number;
	routes: string[];
	warnings: { code: string; route: string; target?: string }[];
	problems: Problem[];
	downloadUrl: string;
	changes: {
		total: number;
		items: { title: string; detail: string; time: number }[];
	};
};

export type BuildState = {
	job: Job | null;
	lastBuild: LastBuild | null;
	runsInBackground: boolean;
	settings: {
		destinationUrl: string;
		search: boolean;
		// Whether this server can run Pagefind; not something to save.
		searchAvailable: boolean;
	};
	// Only on progress requests: false when another process is running the build.
	worked?: boolean;
};

export type ThemeRequest = {
	source: 'wordpress.org' | 'github' | 'local';
	repository?: string;
	release?: string;
	// Only needed when the release has several ZIP files.
	asset?: string;
};

// A newer release of an installed GitHub theme or plugin.
export type Release = {
	name: string;
	current: string;
	latest: string;
	// The ZIP file the update installs, and GitHub's ID of it.
	asset: string;
	assetId: number;
	repository: string;
};

export type ThemeUpdateState = {
	// Null when there is nothing newer, or nothing to compare.
	update: Release | null;
	// Why GitHub could not be asked.
	error: string;
	canUpdate: boolean;
};

export type PluginUpdatesState = {
	updates: ( Release & { slug: string } )[];
	// Why GitHub could not be asked.
	error: string;
	canUpdate: boolean;
};

// One active plugin as export will record it.
export type PluginState = {
	name: string;
	// Null when export leaves it out.
	declaration: {
		source: 'wordpress.org' | 'github';
		slug: string;
		version?: string;
		repository?: string;
		release?: string;
		asset?: string;
		sha256?: string;
	} | null;
	// Why it is left out, or what was assumed.
	warning: string;
};

export type PluginRequest = {
	repository: string;
	release: string;
	// Empty lets the server choose.
	asset: string;
	confirm: boolean;
};

export type SourceState = {
	plugins: PluginState[];
	canInstallPlugins: boolean;
	theme: {
		name: string;
		needed: boolean;
		message: string;
		// What export will use; null while it has to be asked.
		recorded: ThemeRequest | null;
	};
	workflow: string;
	download: { createdAt: number; url: string } | null;
	// What the download's export reported.
	summary: ( SourceCounts & { warnings: string[] } ) | null;
};

export type SourceCounts = {
	posts: number;
	pages: number;
	categories: number;
	tags: number;
	media: number;
	templates: number;
	parts: number;
	patterns: number;
	menus: number;
	fonts: number;
	// Only an upload counts Markdown files; export leaves them out.
	documents?: number;
};

// The last import from this screen, which the server remembers.
export type ImportRun = {
	id: string;
	// `interrupted`: its request was stopped before it could finish.
	status: 'running' | 'succeeded' | 'failed' | 'interrupted';
	// Whether it left the site holding part of the source.
	partial: boolean;
	message: string;
};

export type ImportState = {
	available: boolean;
	// Why not, when unavailable.
	reason: string;
	sampleContent: boolean;
	maxUploadBytes: number;
	import: ImportRun | null;
};

export type ImportUpload = {
	id: string;
	title: string;
	// The website address the source records, or empty when it records none.
	destination: string;
	// The saved address that importing would replace, or empty when nothing is replaced.
	replaces: string;
	counts: SourceCounts;
	theme: {
		slug: string;
		// Package URL; empty when the theme's files are in the source.
		origin: string;
		change: 'install' | 'activate' | 'none';
	};
	plugins: {
		slug: string;
		origin: string;
		change: 'install' | 'activate' | 'none';
	}[];
	sampleContent: boolean;
};
