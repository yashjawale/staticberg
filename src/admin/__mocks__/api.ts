/**
 * Stands in for the REST calls in tests, which choose what each one answers.
 */
import { vi } from 'vitest';

export const api = {
	status: vi.fn(),
	start: vi.fn(),
	saveSettings: vi.fn(),
	advance: vi.fn(),
	cancel: vi.fn(),
	source: vi.fn(),
	createSource: vi.fn(),
	importState: vi.fn(),
	uploadSource: vi.fn(),
	discardUpload: vi.fn(),
	installTheme: vi.fn(),
	importSource: vi.fn(),
	themeUpdate: vi.fn(),
	pluginUpdates: vi.fn(),
	updatePlugin: vi.fn(),
	updateTheme: vi.fn(),
	installPlugin: vi.fn(),
};

// Not a call, so the real one is used.
export const { errorMessage } =
	await vi.importActual< typeof import( '../api' ) >( '../api' );
