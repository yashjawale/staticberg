<?php
/**
 * Removes controls that need WordPress to answer them.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Takes comment forms, login forms, and archive dropdowns out of a rendered page.
 *
 * A static host cannot receive what they submit or serve where they lead. It needs no WordPress.
 */
final class ServerControlRemover {
	/**
	 * Removes the controls from one page.
	 *
	 * @param string $html     Rendered page, updated when something is removed.
	 * @param string $site_url The WordPress home URL; forms that post to another site keep working and stay.
	 * @return list<string> Warning codes for what was removed, each once.
	 */
	public function remove( string &$html, string $site_url ): array {
		// Most pages have none of these, and are left byte for byte as WordPress rendered them.
		if ( 1 !== preg_match( '/wp-comments-post\.php|wp-login\.php|comment-reply|archive-dropdown/', $html ) ) {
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
			$this->remove_with_wrapper( $xpath, $select, 'ancestor::*[' . $this->has_class( 'wp-block-archives-dropdown' ) . '][1]' );
			$codes['archive_dropdown_removed'] = true;
			$modified                          = true;
		}

		if ( $modified ) {
			$html = (string) $document->saveHTML();
		}

		return array_keys( $codes );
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
