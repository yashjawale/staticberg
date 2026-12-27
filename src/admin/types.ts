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
	source: 'wordpress.org' | 'git' | 'local';
	repository?: string;
	commit?: string;
	subdirectory?: string;
	// The tag the commit came from, when one was recorded.
	ref?: string;
};

export type ThemeUpdateState = {
	// Null when there is nothing newer, or nothing to compare.
	update: {
		name: string;
		current: string;
		latest: string;
		commit: string;
		currentCommit: string;
		repository: string;
	} | null;
	// Why GitHub could not be asked.
	error: string;
	canUpdate: boolean;
};

export type SourceState = {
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
	sampleContent: boolean;
};
