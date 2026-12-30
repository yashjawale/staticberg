/**
 * One message in a notice, for screens and cards.
 */
import { Notice } from '@wordpress/ui';
import type { ReactNode } from 'react';

type Props = {
	intent: 'info' | 'success' | 'warning' | 'error';
	children: ReactNode;
};

/**
 * Shows a message as wide as what it sits in.
 *
 * @param props          Component props.
 * @param props.intent   What kind of message it is.
 * @param props.children The message.
 * @return The notice.
 */
export function Message( { intent, children }: Props ) {
	return (
		<Notice.Root intent={ intent } className="staticberg-notice">
			<Notice.Description>{ children }</Notice.Description>
		</Notice.Root>
	);
}
