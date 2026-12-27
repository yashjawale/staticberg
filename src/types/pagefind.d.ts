/**
 * The parts of Pagefind's JavaScript API that the results page uses.
 *
 * Pagefind writes that script into each built site, so there is no module in this repository to read types from.
 */
declare module '*/pagefind/pagefind.js' {
	export type PagefindResult = {
		data: () => Promise< {
			url: string;
			excerpt: string;
			meta: { title?: string };
		} >;
	};

	export function search(
		term: string,
		options?: { filters?: Record< string, string > }
	): Promise< { results: PagefindResult[] } >;
}
