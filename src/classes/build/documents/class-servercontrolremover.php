<?php
/**
 * Removes controls and advertisements that need WordPress to answer them.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Takes comment forms, login forms, and archive and category dropdowns out of a rendered page, along
 * with the head links that advertise WordPress's own endpoints.
 *
 * A static host cannot receive what they submit or serve where they lead. It needs no WordPress.
 */
final class ServerControlRemover {
	/**
	 * Removes the controls from one page.
	 *
	 * @param string $html        Rendered page, updated when something is removed.
	 * @param string $site_url    The WordPress home URL; forms that post to another site keep working and stay.
	 * @param string $rest_prefix First part of REST API addresses, which a site can change.
	 * @return list<string> Warning codes for what was removed, each once. Discovery links are removed without one.
	 */
	public function remove( string &$html, string $site_url, string $rest_prefix = 'wp-json' ): array {
		// A page with none of these is left byte for byte as WordPress rendered it.
		if ( ! str_contains( $html, $rest_prefix ) && 1 !== preg_match( '/wp-comments-post\.php|wp-login\.php|comment-reply|archive-dropdown|wp-block-categories-dropdown|name=["\']cat["\']|api\.w\.org|EditURI|pingback|wlwmanifest|oembed|rest_route/', $html ) ) {
			return array();
		}
		$document = Markup::load_html( $html );
		$site     = UrlParser::parse( $site_url );
		if ( null === $document || ! is_array( $site ) || empty( $site['host'] ) ) {
			return array();
		}

		$xpath    = new \DOMXPath( $document );
		$codes    = array();
		$modified = false;
		foreach ( $xpath->query( '//link[@rel and @href]' ) as $link ) {
			// Nobody sees these and nothing on a static host answers them, so there is nothing to warn about.
			if ( $this->is_discovery_link( $link, $site, $rest_prefix ) ) {
				$this->remove_with_wrapper( $xpath, $link );
				$modified = true;
			}
		}
		foreach ( $xpath->query( '//form[@action]' ) as $form ) {
			$action = UrlParser::parse( $form->getAttribute( 'action' ) );
			if ( false === $action || ! UrlParser::is_same_site( $action, $site ) ) {
				continue;
			}
			$file = basename( (string) ( $action['path'] ?? '' ) );
			if ( 'wp-comments-post.php' === $file ) {
				// The wrapper holds the "Leave a Reply" heading, which would otherwise promise a form.
				$this->remove_with_wrapper( $xpath, $form, 'ancestor::*[' . $this->has_class( 'comment-respond' ) . '][1]' );
				$codes['comment_form_removed'] = true;
				$modified                      = true;
			} elseif ( 'wp-login.php' === $file ) {
				$this->remove_with_wrapper( $xpath, $form, 'parent::*[' . $this->has_class( 'wp-block-loginout' ) . ']' );
				$codes['login_form_removed'] = true;
				$modified                    = true;
			} elseif ( $xpath->query( './/select[@name="cat"]', $form )->length > 0 && 0 === $xpath->query( './/input[@name="s"]', $form )->length ) {
				// The classic Categories widget. A search form with a category filter is left to the search warning.
				$this->remove_dropdown( $xpath, $form, array( 'widget_categories' ), 'WP_Widget_Categories' );
				$codes['category_dropdown_removed'] = true;
				$modified                           = true;
			}
		}
		// Reply links reopen the comment form, so they go with it.
		foreach ( $xpath->query( '//a[' . $this->has_class( 'comment-reply-link' ) . ' or ' . $this->has_class( 'comment-reply-login' ) . ']' ) as $link ) {
			$this->remove_with_wrapper( $xpath, $link, 'parent::*[' . $this->has_class( 'wp-block-comment-reply-link' ) . ' or ' . $this->has_class( 'reply' ) . ']' );
			$codes['comment_form_removed'] = true;
			$modified                      = true;
		}
		// Removed before assets are collected, so the script that only serves the form is not copied.
		foreach ( $xpath->query( '//script[@id="comment-reply-js"]' ) as $script ) {
			$this->remove_with_wrapper( $xpath, $script );
			$modified = true;
		}
		foreach ( $xpath->query( '//select[@name="archive-dropdown"]' ) as $select ) {
			// Choosing a month would open a date archive, which is not exported.
			$this->remove_dropdown( $xpath, $select, array( 'wp-block-archives-dropdown', 'widget_archive' ), 'WP_Widget_Archives' );
			$codes['archive_dropdown_removed'] = true;
			$modified                          = true;
		}
		foreach ( $xpath->query( '//*[' . $this->has_class( 'wp-block-categories-dropdown' ) . ']//select' ) as $select ) {
			// The block's script opens the category by query string, which a static host ignores.
			$this->remove_dropdown( $xpath, $select, array( 'wp-block-categories-dropdown' ), 'render_block_core_categories' );
			$codes['category_dropdown_removed'] = true;
			$modified                           = true;
		}

		if ( $modified ) {
			$html = (string) $document->saveHTML();
		}

		return array_keys( $codes );
	}

	/**
	 * Tells whether a `<link>` advertises the REST API, oEmbed, or XML-RPC of this site.
	 *
	 * @param \DOMElement          $link        A `<link>` element.
	 * @param array<string, mixed> $site        Parsed WordPress home URL.
	 * @param string               $rest_prefix First part of REST API addresses.
	 * @return bool Whether it only makes sense with WordPress running.
	 */
	private function is_discovery_link( \DOMElement $link, array $site, string $rest_prefix ): bool {
		$url = UrlParser::parse( $link->getAttribute( 'href' ) );
		if ( false === $url || ! UrlParser::is_same_site( $url, $site ) ) {
			return false;
		}
		$relations = (array) preg_split( '/\s+/', strtolower( trim( $link->getAttribute( 'rel' ) ) ) );
		if ( array() !== array_intersect( $relations, array( 'https://api.w.org/', 'edituri', 'pingback', 'wlwmanifest' ) ) ) {
			return true;
		}
		if ( ! in_array( 'alternate', $relations, true ) ) {
			return false;
		}
		$type = strtolower( $link->getAttribute( 'type' ) );
		// A JSON alternate can also be a feed file that is exported, so only a REST address counts.
		$is_rest = str_contains( (string) ( $url['path'] ?? '' ), '/' . trim( $rest_prefix, '/' ) . '/' ) || str_contains( (string) ( $url['query'] ?? '' ), 'rest_route=' );

		return str_contains( $type, 'oembed' ) || ( 'application/json' === $type && $is_rest );
	}

	/**
	 * Removes a dropdown that opens a page when an option is chosen: its block or widget, or else its parts.
	 *
	 * @param \DOMXPath   $xpath    Query object of the page.
	 * @param \DOMElement $control  The select element, or the form around it.
	 * @param string[]    $wrappers Class names of the block or widget that holds the dropdown.
	 * @param string      $script   Text that identifies the script WordPress prints after the control.
	 */
	private function remove_dropdown( \DOMXPath $xpath, \DOMElement $control, array $wrappers, string $script ): void {
		$classes = implode( ' or ', array_map( array( $this, 'has_class' ), $wrappers ) );
		if ( null === $xpath->query( 'ancestor::*[' . $classes . ']', $control )->item( 0 ) ) {
			// A widget shown without its usual wrapper leaves a label and a script that would fail without the control.
			foreach ( $xpath->query( 'preceding-sibling::*[1][self::label] | following-sibling::script[contains(., "' . $script . '")][1]', $control ) as $part ) {
				$this->remove_with_wrapper( $xpath, $part );
			}
		}
		$this->remove_with_wrapper( $xpath, $control, 'ancestor::*[' . $classes . '][1]' );
	}

	/**
	 * Removes an element, or the wrapper around it when it has one.
	 *
	 * @param \DOMXPath   $xpath   Query object of the page.
	 * @param \DOMElement $element Element to remove.
	 * @param string      $wrapper XPath from the element to its wrapper, or an empty string.
	 */
	private function remove_with_wrapper( \DOMXPath $xpath, \DOMElement $element, string $wrapper = '' ): void {
		$node = '' === $wrapper ? $element : ( $xpath->query( $wrapper, $element )->item( 0 ) ?? $element );
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native camelCase parentNode property.
		$parent = $node->parentNode;
		// Null once an earlier element took the shared wrapper out.
		if ( null !== $parent ) {
			$parent->removeChild( $node );
		}
	}

	/**
	 * Builds the XPath test for a class name among an element's classes.
	 *
	 * @param string $name Class name.
	 * @return string XPath expression.
	 */
	private function has_class( string $name ): string {
		return 'contains(concat(" ", normalize-space(@class), " "), " ' . $name . ' ")';
	}
}
