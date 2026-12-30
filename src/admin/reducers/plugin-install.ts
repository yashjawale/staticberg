/**
 * State of the form that installs a plugin from a GitHub release.
 */
export type PluginFields = {
	repository: string;
	release: string;
	asset: string;
};

export type PluginInstall = {
	isAdding: boolean;
	fields: PluginFields;
	isTrusted: boolean;
	isInstalling: boolean;
	error: string;
	// What to say about the last install, or an empty string.
	installed: string;
};

export type PluginInstallAction =
	| { type: 'opened' }
	| { type: 'closed' }
	| { type: 'fieldsChanged'; change: Partial< PluginFields > }
	| { type: 'trustChanged'; isTrusted: boolean }
	| { type: 'installStarted' }
	| { type: 'installed'; message: string }
	| { type: 'installFailed'; error: string };

const NO_RELEASE: PluginFields = { repository: '', release: '', asset: '' };

export const INITIAL_PLUGIN_INSTALL: PluginInstall = {
	isAdding: false,
	fields: NO_RELEASE,
	isTrusted: false,
	isInstalling: false,
	error: '',
	installed: '',
};

/**
 * Applies what happened to the plugin form.
 *
 * @param current State before.
 * @param action  What happened.
 * @return State after.
 */
export function pluginInstallReducer(
	current: PluginInstall,
	action: PluginInstallAction
): PluginInstall {
	switch ( action.type ) {
		case 'opened':
			return { ...current, isAdding: true, installed: '' };
		case 'closed':
			// The answers stay, for someone who opens the form again.
			return { ...current, isAdding: false, error: '' };
		case 'fieldsChanged':
			return {
				...current,
				fields: { ...current.fields, ...action.change },
			};
		case 'trustChanged':
			return { ...current, isTrusted: action.isTrusted };
		case 'installStarted':
			return {
				...current,
				isInstalling: true,
				error: '',
				installed: '',
			};
		case 'installed':
			// The next plugin is a new form, with trust asked again.
			return { ...INITIAL_PLUGIN_INSTALL, installed: action.message };
		case 'installFailed':
			return { ...current, error: action.error, isInstalling: false };
	}
}
