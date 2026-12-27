<?php
/**
 * Prepares rendered pages for search on a static site.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Points search forms at the results page and tells Pagefind what to index. It needs no WordPress.
 *
 * Pagefind reads `data-pagefind-*` attributes: once any page has `data-pagefind-body`, only marked pages are
 * indexed, so listings and archives, which repeat the content of other pages, never show up as results.
 */
final class SearchMarkup {
	/**
	 * Parts of a page that belong to other pages or to nobody, by XPath from the indexed element.
	 */
	private const IGNORED = './/nav | .//form | .//*[contains(concat(" ", normalize-space(@class), " "), " wp-block-post-title ")] | .//*[contains(concat(" ", normalize-space(@class), " "), " wp-block-query ")] | .//*[contains(concat(" ", normalize-space(@class), " "), " wp-block-comments ")] | .//*[contains(concat(" ", normalize-space(@class), " "), " wp-block-post-navigation-link ")]';

	/**
	 * Points the Search block and links to search results at the static results page.
	 *
	 * The Search block submits `?s=term` to the home page, which a static host answers with the home page.
	 * Other search forms are left alone, so that link diagnostics still report them.
	 *
	 * @param string $html       Rendered page, updated when something is changed.
	 * @param string $site_url   The WordPress home URL.
	 * @param string $search_url Address of the results page on the WordPress site.
	 */
	public function point_at_results( string &$html, string $site_url, string $search_url ): void {
		// A page with neither is left byte for byte as WordPress rendered it.
		if ( ! str_contains( $html, 'wp-block-search' ) && 1 !== preg_match( '/(?:\?|&amp;|&#038;|&)s=/', $html ) ) {
			return;
		}
		$document = Markup::load_html( $html );
		$site     = UrlParser::parse( $site_url );
		if ( null === $document || ! is_array( $site ) ) {
			return;
		}

		$xpath    = new \DOMXPath( $document );
		$modified = false;
		foreach ( $xpath->query( '//form[contains(concat(" ", normalize-space(@class), " "), " wp-block-search ")][.//input[@name="s"]]' ) as $form ) {
			$action = UrlParser::parse( $form->getAttribute( 'action' ) );
			// A block pointed at another site keeps searching there.
			if ( false !== $action && UrlParser::is_same_site( $action, $site ) ) {
				$form->setAttribute( 'action', $search_url );
				$modified = true;
			}
		}
		foreach ( $xpath->query( '//a[@href]' ) as $link ) {
			$term = $this->get_search_term( $link->getAttribute( 'href' ), $site );
			if ( null !== $term ) {
				$link->setAttribute( 'href', $search_url . '?s=' . rawurlencode( $term ) );
				$modified = true;
			}
		}

		if ( $modified ) {
			$html = (string) $document->saveHTML();
		}
	}

	/**
	 * Marks what a search finds on a post or page: its content, its title, and what kind of content it is.
	 *
	 * The Post Content block holds what the author wrote, as WordPress's own search does; the rest of `<main>` is
	 * the template's, such as a byline repeated on every post. A template without that block leaves only `<main>`.
	 *
	 * The title is stated as metadata, which Pagefind searches and shows, and is kept out of the indexed text so
	 * that excerpts do not begin by repeating it.
	 *
	 * @param string $html     Rendered page, updated.
	 * @param string $title    Plain-text title shown in results; empty lets Pagefind use the first heading.
	 * @param string $type     Post type, which a Search block limited to one kind of content asks for.
	 * @param bool   $is_empty Whether the post has no content, in which case the template's text is not its content.
	 */
	public function mark_content( string &$html, string $title, string $type, bool $is_empty = false ): void {
		$document = Markup::load_html( $html );
		if ( null === $document ) {
			return;
		}
		$xpath = new \DOMXPath( $document );
		$main  = $xpath->query( '//main' )->item( 0 ) ?? $xpath->query( '//body' )->item( 0 );
		if ( ! $main instanceof \DOMElement ) {
			return;
		}

		$parts = array();
		if ( ! $is_empty ) {
			// A Query Loop may print the content of other posts.
			$parts = iterator_to_array( $xpath->query( '//*[contains(concat(" ", normalize-space(@class), " "), " wp-block-post-content ")][not(ancestor::*[contains(concat(" ", normalize-space(@class), " "), " wp-block-query ")])]' ) );
			$parts = $parts ? $parts : array( $main );
		}

		$has_text = false;
		foreach ( $parts as $part ) {
			$part->setAttribute( 'data-pagefind-body', '' );
			foreach ( $xpath->query( self::IGNORED, $part ) as $ignored ) {
				$ignored->setAttribute( 'data-pagefind-ignore', 'true' );
			}
			$has_text = $has_text || $xpath->query( './/text()[normalize-space()][not(ancestor::script or ancestor::style or ancestor::*[@data-pagefind-ignore])]', $part )->length > 0;
		}
		// Pagefind drops a page with no indexed words, so one with nothing but a title is indexed by its title.
		if ( ! $has_text && '' !== $title ) {
			$stand_in = $document->createElement( 'span' );
			$stand_in->setAttribute( 'data-pagefind-body', '' );
			$stand_in->setAttribute( 'hidden', '' );
			$stand_in->appendChild( $document->createTextNode( $title ) );
			$main->appendChild( $stand_in );
		}

		$stated = array( array( 'data-pagefind-filter', 'type[content]', $type ) );
		if ( '' !== $title ) {
			$stated[] = array( 'data-pagefind-meta', 'title[content]', $title );
		}
		foreach ( $stated as list( $attribute, $name, $value ) ) {
			$meta = $document->createElement( 'meta' );
			$meta->setAttribute( $attribute, $name );
			$meta->setAttribute( 'content', $value );
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native camelCase firstChild property.
			$main->insertBefore( $meta, $main->firstChild );
		}
		$html = (string) $document->saveHTML();
	}

	/**
	 * Keeps a page, such as the 404 page, out of the index even on a site where nothing else is marked.
	 *
	 * @param string $html Rendered page, updated.
	 */
	public function exclude( string &$html ): void {
		$document = Markup::load_html( $html );
		$body     = $document?->getElementsByTagName( 'body' )->item( 0 );
		if ( null === $body ) {
			return;
		}
		$body->setAttribute( 'data-pagefind-ignore', 'all' );
		$html = (string) $document->saveHTML();
	}

	/**
	 * Completes the results page: adds the results container when the theme gave no place for it, and its files.
	 *
	 * @param string $html      Rendered results page, updated.
	 * @param string $container Markup of the container, used when the page has none.
	 * @param string $asset_url Published URL of the directory that holds the script and style, without a trailing slash.
	 * @param string $version   Version of those files, added to their addresses.
	 * @throws RenderException With `invalid_html` when the page cannot be parsed.
	 */
	public function complete_results_page( string &$html, string $container, string $asset_url, string $version ): void {
		$document = Markup::load_html( $html ) ?? throw new RenderException( 'invalid_html', 'The search results page could not be parsed.' );
		$xpath    = new \DOMXPath( $document );
		$head     = $xpath->query( '//head' )->item( 0 );
		$body     = $xpath->query( '//body' )->item( 0 );
		if ( ! $head instanceof \DOMElement || ! $body instanceof \DOMElement ) {
			throw new RenderException( 'invalid_html', 'The search results page has no head or body.' );
		}

		if ( 0 === $xpath->query( '//*[@data-staticberg-search]' )->length ) {
			$parsed = Markup::load_html( '<meta charset="utf-8"><body>' . $container . '</body>' );
			$node   = $parsed?->getElementsByTagName( 'div' )->item( 0 );
			if ( null !== $node ) {
				( $xpath->query( '//main' )->item( 0 ) ?? $body )->appendChild( $document->importNode( $node, true ) );
			}
		}
		$style = $document->createElement( 'link' );
		$style->setAttribute( 'rel', 'stylesheet' );
		$style->setAttribute( 'href', $asset_url . '/search.css?ver=' . $version );
		$head->appendChild( $style );
		$script = $document->createElement( 'script' );
		$script->setAttribute( 'type', 'module' );
		$script->setAttribute( 'src', $asset_url . '/search.js?ver=' . $version );
		$body->appendChild( $script );
		$body->setAttribute( 'data-pagefind-ignore', 'all' );

		$html = (string) $document->saveHTML();
	}

	/**
	 * Reads the term of a link to this site's search results.
	 *
	 * Only a plain `?s=term` on the home page counts; a link with anything more, such as a category, stays
	 * reported rather than being silently widened.
	 *
	 * @param string               $href Link address.
	 * @param array<string, mixed> $site Parsed WordPress home URL.
	 * @return string|null The term, or null when the link is something else.
	 */
	private function get_search_term( string $href, array $site ): ?string {
		$url = UrlParser::parse( $href );
		if ( false === $url || ! isset( $url['query'] ) || ( isset( $url['host'] ) && ! UrlParser::is_same_site( $url, $site ) ) ) {
			return null;
		}
		$home = rtrim( (string) ( $site['path'] ?? '' ), '/' ) . '/';
		$path = (string) ( $url['path'] ?? '' );
		if ( '' !== $path && $path !== $home ) {
			return null;
		}
		$query = array();
		parse_str( $url['query'], $query );

		return array( 's' ) === array_keys( $query ) && is_string( $query['s'] ) ? $query['s'] : null;
	}
}
