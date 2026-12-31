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
 * A stretch of one text node, and where it is in the code.
 */
type Part = {
	node: globalThis.Text;
	from: number;
	start: number;
	length: number;
};

/**
 * The text of an editable element, and the nodes that hold it.
 */
type Text = { text: string; parts: Part[] };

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
 * Reads the code in an editable element, through any formatting, where a line break may be an element.
 *
 * @param element Editable element.
 * @return The text, and where it is.
 */
export function readText( element: Element ): Text {
	const read: Text = { text: '', parts: [] };
	const walk = ( parent: Node ) => {
		for ( const node of parent.childNodes ) {
			if ( node.nodeType === 3 ) {
				// The editor adds zero-width characters of its own, around formatting and for the caret.
				let from = 0;
				for ( const piece of ( node.textContent ?? '' ).split(
					'\uFEFF'
				) ) {
					if ( piece ) {
						read.parts.push( {
							node: node as globalThis.Text,
							from,
							start: read.text.length,
							length: piece.length,
						} );
						read.text += piece;
					}
					from += piece.length + 1;
				}
			} else if ( node.nodeName === 'BR' ) {
				// Some breaks are only there so that the caret has somewhere to go.
				if (
					! ( node as Element ).hasAttribute(
						'data-rich-text-padding'
					)
				) {
					read.text += '\n';
				}
			} else if (
				node.nodeType === 1 &&
				// A comment is shown in the editor but is not part of the code.
				! ( node as Element ).hasAttribute( 'data-rich-text-comment' )
			) {
				walk( node );
			}
		}
	};
	walk( element );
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
		if ( ! code ) {
			clear();
			return;
		}
		const read = readText( code );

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
			// A token may run over several nodes: a comment of several lines, or partly bold.
			while (
				first < read.parts.length &&
				read.parts[ first ].start + read.parts[ first ].length <= start
			) {
				first++;
			}
			for (
				let index = first;
				index < read.parts.length && read.parts[ index ].start < end;
				index++
			) {
				const part = read.parts[ index ];
				const from = Math.max( start - part.start, 0 );
				const to = Math.min( end - part.start, part.length );
				if ( from < to ) {
					const range = block.ownerDocument.createRange();
					range.setStart( part.node, part.from + from );
					range.setEnd( part.node, part.from + to );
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
