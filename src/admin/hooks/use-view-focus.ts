/**
 * Keeps keyboard focus on the screen when one view replaces another.
 */
import { useEffect, useRef } from '@wordpress/element';

/**
 * Focuses the new heading after a change of view that removed the focused control.
 *
 * @param view Names the view; `loading` until the first one.
 * @return Ref for the element that holds the views.
 */
export function useViewFocus( view: string ) {
	const container = useRef< HTMLDivElement >( null );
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

	return container;
}
