/**
 * Types of the parts of editor packages the editor script uses. WordPress provides these packages at run
 * time, so they are not installed.
 */
declare module '@wordpress/blocks' {
	export function registerBlockVariation(
		block: string,
		variation: Record< string, unknown >
	): void;
}

declare module '@wordpress/block-editor' {
	export const InspectorControls: import('react').ComponentType< {
		children: import('react').ReactNode;
	} >;
}

declare module '@wordpress/compose' {
	export function createHigherOrderComponent< Props >(
		map: (
			component: import('react').ComponentType< Props >
		) => import('react').ComponentType< Props >,
		name: string
	): (
		component: import('react').ComponentType< Props >
	) => import('react').ComponentType< Props >;
}

declare module '@wordpress/hooks' {
	export function addFilter(
		hook: string,
		namespace: string,
		callback: unknown
	): void;
}

declare module '@wordpress/dom-ready' {
	export default function domReady( callback: () => void ): void;
}
