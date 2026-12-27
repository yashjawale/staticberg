/**
 * Fills the static search results page from the Pagefind index.
 *
 * Runs on the published site, without WordPress, so every visible string comes from the page.
 */

const RESULTS_PER_STEP = 10;

/**
 * Lists one more batch of results.
 *
 * @param {Object[]}         results Pagefind results, each loading its page on demand.
 * @param {HTMLOListElement} list    Results list.
 * @return {Promise<HTMLAnchorElement|undefined>} The first link added.
 */
async function addResults( results, list ) {
	const start = list.children.length;
	const pages = await Promise.all(
		results
			.slice( start, start + RESULTS_PER_STEP )
			.map( ( result ) => result.data() )
	);
	const links = pages.map( ( page ) => {
		const item = document.createElement( 'li' );
		const heading = document.createElement( 'h2' );
		const link = document.createElement( 'a' );
		const excerpt = document.createElement( 'p' );
		link.href = page.url;
		link.textContent = page.meta.title || page.url;
		// Pagefind escapes the page's text and adds only <mark> around the matches.
		excerpt.innerHTML = page.excerpt;
		heading.append( link );
		item.append( heading, excerpt );
		list.append( item );

		return link;
	} );

	return links[ 0 ];
}

/**
 * Searches for the term in the address and shows what was found.
 *
 * @param {HTMLElement} root Results container written by the build.
 */
async function search( root ) {
	const text = JSON.parse( root.dataset.text );
	const status = root.querySelector( '.staticberg-search__status' );
	const list = root.querySelector( '.staticberg-search__results' );
	const more = root.querySelector( '.staticberg-search__more' );
	const query = new URLSearchParams( window.location.search );
	const term = ( query.get( 's' ) ?? '' ).trim();

	document
		.querySelectorAll( '.wp-block-search input[name="s"]' )
		.forEach( ( input ) => {
			input.value = term;
		} );
	if ( ! term ) {
		status.textContent = text.prompt;
		return;
	}
	status.textContent = text.loading;
	try {
		// Pagefind takes the site's path prefix from where this file is loaded.
		const pagefind = await import( '../pagefind/pagefind.js' );
		// A Search block limited to one kind of content, such as pages, sends it along.
		const type = query.get( 'post_type' );
		const { results } = await pagefind.search(
			term,
			type && type !== 'any' ? { filters: { type } } : {}
		);
		await addResults( results, list );
		// A replacer function, so a "$" in the term is not read as a replacement pattern.
		status.textContent = results.length
			? text.found
					.replace( '%2$d', () => results.length )
					.replace( '%1$s', () => term )
			: text.none.replace( '%s', () => term );
		// The theme's own message, when its template has one, is what people see in place of ours.
		const none = root.querySelector( '.staticberg-search__none' );
		if ( ! results.length && none ) {
			none.hidden = false;
			// Ours stays for screen readers, which would not hear the other appear.
			status.classList.add( 'staticberg-search__status--quiet' );
		}
		more.hidden = list.children.length >= results.length;
		more.addEventListener( 'click', async () => {
			more.disabled = true;
			const first = await addResults( results, list );
			more.disabled = false;
			more.hidden = list.children.length >= results.length;
			// The button may be gone, so move on to what it added.
			first?.focus();
		} );
	} catch ( error ) {
		status.textContent = text.failed;
		throw error;
	}
}

const container = document.querySelector( '[data-staticberg-search]' );
if ( container ) {
	search( container );
}
