/**
 * Highlighting of a code block while it is edited.
 *
 * The text stays editable and unchanged: the CSS Custom Highlight API colors ranges of it. The server finds
 * the tokens, so they are the ones the published page shows.
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * A stretch of the code and the highlighter's class for it.
 */
export type Token = { start: number; end: number; name: string };

/**
 * The text of an editable element, and where in it each node starts.
 */
type Text = { text: string; nodes: [ globalThis.Text, number ][] };

/**
 * Reads the tokens out of highlighted HTML.
 *
 * @param html Highlighted code, as the server returns it.
 * @return The tokens, by their position in the code. Nested spans give the innermost class.
 */
export function getTokens( html: string ): Token[] {
	const template = document.createElement( 'template' );
	template.innerHTML = html;
	const walker = document.createTreeWalker(
		template.content,
		4 // NodeFilter.SHOW_TEXT.
	);
	const tokens: Token[] = [];
	let start = 0;
	for ( let node = walker.nextNode(); node; node = walker.nextNode() ) {
		const end = start + ( node.textContent ?? '' ).length;
		const name = node.parentElement?.classList[ 0 ];
		if ( name ) {
			tokens.push( { start, end, name } );
		}
		start = end;
	}
	return tokens;
}

/**
 * Reads the code in an editable element, where a line break may be an element.
 *
 * @param element Editable element.
 * @return The text, or null when it has formatting of its own, which is published without highlighting.
 */
export function readText( element: Element ): Text | null {
	const read: Text = { text: '', nodes: [] };
	for ( const node of element.childNodes ) {
		if ( node.nodeType === 3 ) {
			read.nodes.push( [ node as globalThis.Text, read.text.length ] );
			read.text += node.textContent;
		} else if ( node.nodeName === 'BR' ) {
			// The editor adds some breaks only so that the caret has somewhere to go.
			if ( ! ( node as Element ).hasAttribute( 'data-rich-text-padding' ) ) {
				read.text += '\n';
			}
		} else if ( node.nodeType === 1 ) {
			return null;
		}
	}
	return read;
}

/**
 * Keeps one code block colored as it changes.
 *
 * @param clientId Editor identifier of the block.
 * @param language Language the block names.
 * @return Removes the colors and stops watching.
 */
export function highlightBlock(
	clientId: string,
	language: string
): () => void {
	// The block is in the editor's frame where there is one.
	const block =
		document.getElementById( `block-${ clientId }` ) ??
		document
			.querySelector< HTMLIFrameElement >( 'iframe[name="editor-canvas"]' )
			?.contentDocument?.getElementById( `block-${ clientId }` );
	const view = block?.ownerDocument.defaultView as
		| ( Window & typeof globalThis )
		| null
		| undefined;
	// Without the API, the code is shown plain, as before.
	if ( ! block || ! view?.CSS?.highlights ) {
		return () => {};
	}
	const highlights = view.CSS.highlights;

	let painted: [ Highlight, Range ][] = [];
	let known: { text: string; tokens: Token[] } | undefined;
	let timer = 0;
	let stopped = false;

	const clear = () => {
		for ( const [ highlight, range ] of painted ) {
			highlight.delete( range );
		}
		painted = [];
	};

	const paint = () => {
		const code = block.querySelector< HTMLElement >( 'code' );
		const read = code && readText( code );
		if ( ! code || ! read ) {
			clear();
			return;
		}

		if ( known?.text !== read.text ) {
			// The old colors stay until the new ones arrive, so that typing does not flicker.
			window.clearTimeout( timer );
			timer = window.setTimeout( () => request( read.text ), 300 );
			return;
		}

		const color = view.getComputedStyle( code ).color;
		// Set only when it differs, as setting it is itself a change this watches.
		if (
			code.style.getPropertyValue( '--staticberg-code-text' ) !== color
		) {
			code.style.setProperty( '--staticberg-code-text', color );
		}

		clear();
		// Tokens and nodes are both in order, so the nodes before the last token are not looked at again.
		let first = 0;
		for ( const { start, end, name } of known.tokens ) {
			let highlight = highlights.get( `staticberg-${ name }` );
			if ( ! highlight ) {
				highlight = new view.Highlight();
				highlights.set( `staticberg-${ name }`, highlight );
			}
			// A token may run over several nodes, such as a comment of several lines.
			while (
				first < read.nodes.length &&
				read.nodes[ first ][ 1 ] + read.nodes[ first ][ 0 ].length <= start
			) {
				first++;
			}
			for (
				let index = first;
				index < read.nodes.length && read.nodes[ index ][ 1 ] < end;
				index++
			) {
				const [ node, offset ] = read.nodes[ index ];
				const from = Math.max( start - offset, 0 );
				const to = Math.min( end - offset, node.length );
				if ( from < to ) {
					const range = block.ownerDocument.createRange();
					range.setStart( node, from );
					range.setEnd( node, to );
					highlight.add( range );
					painted.push( [ highlight, range ] );
				}
			}
		}
	};

	const request = async ( text: string ) => {
		let html: string | null = null;
		try {
			( { html } = await apiFetch< { html: string | null } >( {
				path: '/staticberg/v1/highlight',
				method: 'POST',
				data: { code: text, language },
			} ) );
		} catch {
			// Colors are an aid: without an answer the code stays plain until it changes again.
		}
		if ( ! stopped ) {
			known = { text, tokens: getTokens( html ?? '' ) };
			paint();
		}
	};

	const observer = new view.MutationObserver( paint );
	observer.observe( block, {
		subtree: true,
		childList: true,
		characterData: true,
		attributes: true,
		attributeFilter: [ 'class', 'style' ],
	} );
	paint();

	return () => {
		stopped = true;
		window.clearTimeout( timer );
		observer.disconnect();
		clear();
	};
}
