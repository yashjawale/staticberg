<?php
/**
 * Rewrites rendered HTML URLs for a static deployment base URL.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Traits\Singleton;

/**
 * Rewrites same-site URLs while preserving external dependencies.
 */
final class UrlRewriter {
	use Singleton;

	/**
	 * Rewrites local URL-bearing HTML attributes to the destination site.
	 *
	 * @param string        $html           Rendered page markup.
	 * @param string        $source_url     WordPress site URL.
	 * @param string        $destination_url Published static-site URL, optionally with a path prefix.
	 * @param string|null   $reference_url Current source route, for resolving relative references.
	 * @param string[]|null $available_feed_aliases Feed XML aliases that will be present in output.
	 * @return string Rewritten markup.
	 * @throws RenderException When either URL is invalid or the HTML cannot be parsed.
	 */
	public function rewrite_html( string $html, string $source_url, string $destination_url, ?string $reference_url = null, ?array $available_feed_aliases = null ): string {
		$source   = $this->parse_site_urls( $source_url, $destination_url )[0];
		$document = Markup::load_html( $html ) ?? throw new RenderException( 'invalid_html', 'A rendered route could not be parsed as HTML.' );

		// Removing unsupported feed links mutates the DOM, so iterate a snapshot instead of its live node list.
		$destination_base = rtrim( $destination_url, '/' );
		$elements         = iterator_to_array( $document->getElementsByTagName( '*' ) );
		foreach ( $elements as $element ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement exposes the native tagName property in camelCase.
			$tag_name     = strtolower( $element->tagName );
			$is_feed_link = 'link' === $tag_name
				&& preg_match( '/(?:^|\s)alternate(?:\s|$)/i', $element->getAttribute( 'rel' ) )
				&& preg_match( '#(?:rss|atom|rdf)\+xml#i', $element->getAttribute( 'type' ) );
			if ( $is_feed_link ) {
				$feed_url = $this->rewrite_feed_url( $element->getAttribute( 'href' ), $source, $destination_base, $available_feed_aliases );
				if ( null === $feed_url ) {
					// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes its native parentNode property in camelCase.
					$element->parentNode?->removeChild( $element );
					continue;
				}
				$element->setAttribute( 'href', $feed_url );
			}

			foreach ( array( 'href', 'src', 'poster', 'action', 'data' ) as $attribute ) {
				if ( $element->hasAttribute( $attribute ) ) {
					if ( ! ( $is_feed_link && 'href' === $attribute ) ) {
						$element->setAttribute( $attribute, $this->rewrite_url( $element->getAttribute( $attribute ), $source, $destination_base, $reference_url ) );
					}
				}
			}

			foreach ( array( 'srcset', 'imagesrcset' ) as $srcset_attribute ) {
				if ( $element->hasAttribute( $srcset_attribute ) ) {
					$element->setAttribute( $srcset_attribute, $this->rewrite_srcset( $element->getAttribute( $srcset_attribute ), $source, $destination_base, $reference_url ) );
				}
			}

			if ( $element->hasAttribute( 'style' ) ) {
				$element->setAttribute( 'style', $this->rewrite_css( $element->getAttribute( 'style' ), $source_url, $destination_url, $reference_url ) );
			}
			if ( 'meta' === $tag_name && Markup::is_image_metadata( $element ) ) {
				$element->setAttribute( 'content', $this->rewrite_url( $element->getAttribute( 'content' ), $source, $destination_base, $reference_url ) );
			}
			if ( in_array( $tag_name, array( 'script', 'style' ), true ) ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement exposes the native childNodes property in camelCase.
				foreach ( $element->childNodes as $child ) {
					// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native nodeType property in camelCase.
					$node_type = $child->nodeType;
					if ( XML_TEXT_NODE === $node_type || XML_CDATA_SECTION_NODE === $node_type ) {
						// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native nodeValue property in camelCase.
						$node_value = $child->nodeValue;
						if ( 'style' === $tag_name ) {
							$node_value = $this->rewrite_css( $node_value, $source_url, $destination_url, $reference_url );
						} else {
							$node_value = $this->rewrite_embedded_source_origin( $node_value, $source, $destination_base );
						}
						// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native nodeValue property in camelCase.
						$child->nodeValue = $node_value;
					}
				}
			}
		}

		$html = (string) $document->saveHTML();

		return $this->rewrite_embedded_source_origin( $html, $source, $destination_base, true );
	}

	/**
	 * Rewrites same-site URLs in XML feeds and sitemap documents.
	 *
	 * @param string        $xml             XML document.
	 * @param string        $source_url      WordPress site URL.
	 * @param string        $destination_url Published static-site URL.
	 * @param string|null   $reference_url Current source route, for embedded feed content.
	 * @param string[]|null $available_feed_aliases Feed XML aliases that will be present in output.
	 * @return string Rewritten XML.
	 * @throws RenderException When a URL is invalid or XML cannot be parsed.
	 */
	public function rewrite_xml( string $xml, string $source_url, string $destination_url, ?string $reference_url = null, ?array $available_feed_aliases = null ): string {
		$source           = $this->parse_site_urls( $source_url, $destination_url )[0];
		$destination_base = rtrim( $destination_url, '/' );
		$document         = Markup::load_xml( $xml ) ?? throw new RenderException( 'invalid_xml', 'The rendered XML could not be parsed for URL rewriting.' );

		$xpath = new \DOMXPath( $document );
		// Elements are written through textContent: PHP reads a value assigned to their nodeValue as markup, dropping each `&`.
		// Namespace-independent selection lets RSS, Atom, and sitemap XML share the same rewrite pass.
		foreach ( $xpath->query( '//*[local-name()="encoded" or local-name()="description" or local-name()="summary" or local-name()="content"]' ) as $content ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native textContent property in camelCase.
			$content->textContent = $this->rewrite_embedded_html( $content->textContent, $source_url, $destination_url, $reference_url, $available_feed_aliases );
		}
		foreach ( $xpath->query( '//*[local-name()="comments" or local-name()="commentRss"]' ) as $comment_link ) {
			// WordPress comment feeds are not exported, so remove their advertised endpoints rather than leave dead links.
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native parentNode property in camelCase.
			$comment_link->parentNode->removeChild( $comment_link );
		}
		foreach ( $xpath->query( '//@href | //@url | //@src | //@about | //@resource | //*[local-name()="loc" or local-name()="link" or local-name()="id" or local-name()="guid" or local-name()="uri"]' ) as $node ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native nodeType property in camelCase.
			$node_type = $node->nodeType;
			if ( XML_ATTRIBUTE_NODE === $node_type ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native nodeValue property in camelCase.
				$node_value = $node->nodeValue;
				$node_value = $this->rewrite_url( $node_value, $source, $destination_base );
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native nodeValue property in camelCase.
				$node->nodeValue = $node_value;
				continue;
			}
			if ( XML_ELEMENT_NODE === $node_type ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement exposes the native camelCase localName property.
				if ( 'guid' === $node->localName && 'false' === strtolower( $node->getAttribute( 'isPermaLink' ) ) ) {
					continue;
				}
				$is_feed_link = $node->hasAttribute( 'rel' )
				&& preg_match( '/(?:^|\s)(?:self|alternate)(?:\s|$)/i', $node->getAttribute( 'rel' ) )
				&& preg_match( '#(?:rss|atom|rdf)\+xml#i', $node->getAttribute( 'type' ) );
				foreach ( array( 'href', 'url', 'src' ) as $attribute ) {
					if ( $node->hasAttribute( $attribute ) ) {
						$rewrite = 'href' === $attribute && $is_feed_link
							? $this->rewrite_feed_url( $node->getAttribute( $attribute ), $source, $destination_base, $available_feed_aliases )
							: $this->rewrite_url( $node->getAttribute( $attribute ), $source, $destination_base, $reference_url );
						if ( null === $rewrite ) {
							// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes its native parentNode property in camelCase.
							$node->parentNode?->removeChild( $node );
							break;
						}
						$node->setAttribute( $attribute, $rewrite );
					}
				}
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native textContent property in camelCase.
				$node_value = trim( $node->textContent );
				$node_value = $this->rewrite_url( $node_value, $source, $destination_base );
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native textContent property in camelCase.
				$node->textContent = $node_value;
				continue;
			}
		}
		foreach ( $xpath->query( '//processing-instruction("xml-stylesheet")' ) as $processing_instruction ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native parentNode property in camelCase.
			$processing_instruction->parentNode->removeChild( $processing_instruction );
		}

		$rewritten = $this->rewrite_embedded_source_origin( (string) $document->saveXML(), $source, $destination_base, true );
		if ( function_exists( 'site_url' ) ) {
			$installation = UrlParser::parse( site_url( '/' ) );
			if ( is_array( $installation ) && ! empty( $installation['host'] ) ) {
				$rewritten = $this->rewrite_embedded_source_origin( $rewritten, $installation, $destination_base, true );
			}
		}

		return $rewritten;
	}

	/**
	 * Rewrites URLs inside HTML fragments embedded in XML feeds.
	 *
	 * @param string        $html            Embedded HTML fragment.
	 * @param string        $source_url      WordPress site URL.
	 * @param string        $destination_url Published static-site URL.
	 * @param string|null   $reference_url Current source route, for resolving relative references.
	 * @param string[]|null $available_feed_aliases Feed XML aliases that will be present in output.
	 * @return string Rewritten fragment without an added document wrapper.
	 * @throws RenderException When the fragment cannot be parsed.
	 */
	private function rewrite_embedded_html( string $html, string $source_url, string $destination_url, ?string $reference_url = null, ?array $available_feed_aliases = null ): string {
		if ( '' === trim( $html ) ) {
			return $html;
		}

		$rewritten = $this->rewrite_html( $html, $source_url, $destination_url, $reference_url, $available_feed_aliases );
		$document  = Markup::load_html( $rewritten ) ?? throw new RenderException( 'invalid_html', 'Embedded feed content could not be parsed after rewriting.' );

		$body = $document->getElementsByTagName( 'body' )->item( 0 );
		if ( ! $body instanceof \DOMElement ) {
			return $rewritten;
		}

		$fragment = '';
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement exposes the native childNodes property in camelCase.
		foreach ( $body->childNodes as $child ) {
			$fragment .= $document->saveHTML( $child );
		}

		return $fragment;
	}

	/**
	 * Rewrites absolute same-site URLs in plain-text metadata such as robots.txt.
	 *
	 * @param string $text            Plain-text metadata.
	 * @param string $source_url      WordPress site URL.
	 * @param string $destination_url Published static-site URL.
	 * @return string Rewritten plain text.
	 * @throws RenderException When a URL is invalid.
	 */
	public function rewrite_text( string $text, string $source_url, string $destination_url ): string {
		[ $source, $destination ] = $this->parse_site_urls( $source_url, $destination_url );
		$destination_base         = rtrim( $destination_url, '/' );

		$rewritten        = (string) preg_replace_callback(
			'#https?://[^\s<>"\']+#i',
			function ( array $matches ) use ( $source, $destination_base ): string {
				return $this->rewrite_url( $matches[0], $source, $destination_base );
			},
			$text
		);
		$destination_path = rtrim( $destination['path'] ?? '', '/' );
		$source_path      = $source['path'] ?? '';

		return (string) preg_replace_callback(
			'/^(Allow|Disallow):[ \t]*(\/\S*)[ \t]*$/mi',
			static fn( array $matches ): string => $matches[1] . ': ' . $destination_path . '/' . ltrim( UrlParser::strip_base_path( $matches[2], $source_path ), '/' ),
			$rewritten
		);
	}

	/**
	 * Rewrites absolute and root-relative same-site URLs in copied stylesheets.
	 *
	 * @param string      $css             Stylesheet text.
	 * @param string      $source_url      WordPress site URL.
	 * @param string      $destination_url Published static-site URL.
	 * @param string|null $reference_url Current source route when rewriting inline CSS.
	 * @return string Rewritten CSS.
	 * @throws RenderException When either URL is invalid.
	 */
	public function rewrite_css( string $css, string $source_url, string $destination_url, ?string $reference_url = null ): string {
		$source           = $this->parse_site_urls( $source_url, $destination_url )[0];
		$destination_base = rtrim( $destination_url, '/' );

		foreach ( ( new CssReferenceExtractor() )->extract( $css ) as $url ) {
			$parts = UrlParser::parse( $url );
			if ( false === $parts || ( ! isset( $parts['scheme'], $parts['host'] ) && ! str_starts_with( $url, '/' ) && null === $reference_url ) ) {
				continue;
			}
			$rewritten = $this->rewrite_url( $url, $source, $destination_base, $reference_url );
			if ( $rewritten !== $url ) {
				// Match the complete CSS URL token; a plain substring replacement can corrupt similarly named assets.
				$pattern = '#(?<=[("\'])' . preg_quote( $url, '#' ) . '(?=["\')\s])#';
				$css     = (string) preg_replace( $pattern, $rewritten, $css );
			}
		}
		$css = $this->rewrite_embedded_source_origin( $css, $source, $destination_base );

		return $css;
	}

	/**
	 * Parses the WordPress site URL and the destination URL that every rewrite needs.
	 *
	 * @param string $source_url      WordPress site URL.
	 * @param string $destination_url Published static-site URL.
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>} Parsed source and destination URLs.
	 * @throws RenderException When either URL has no host, or the destination has no scheme.
	 */
	private function parse_site_urls( string $source_url, string $destination_url ): array {
		$source      = UrlParser::parse( $source_url );
		$destination = UrlParser::parse( $destination_url );
		if ( ! is_array( $source ) || ! is_array( $destination ) || empty( $source['host'] ) || empty( $destination['host'] ) || empty( $destination['scheme'] ) ) {
			throw new RenderException( 'invalid_url', 'The source or destination URL is invalid.' );
		}

		return array( $source, $destination );
	}

	/**
	 * Rewrites a single URL only when it targets the source site.
	 *
	 * @param string               $url URL to rewrite.
	 * @param array<string, mixed> $source Parsed source URL.
	 * @param string               $destination_base Destination URL without a trailing slash.
	 * @param string|null          $reference_url Source route used to resolve relative URLs.
	 * @return string Rewritten or unchanged URL.
	 */
	private function rewrite_url( string $url, array $source, string $destination_base, ?string $reference_url = null ): string {
		if ( '' === $url || str_starts_with( $url, '#' ) ) {
			return $url;
		}
		if ( str_starts_with( $url, '?' ) ) {
			$query_args = array();
			parse_str( substr( $url, 1 ), $query_args );
			$resolved   = ( new QueryRouteMapper() )->resolve( $query_args );
			$paged      = $resolved['paged'];
			$query_path = $resolved['path'];
			if ( null === $query_path ) {
				if ( $paged <= 1 || ! empty( $resolved['remaining'] ) || null === $reference_url ) {
					return $url;
				}
				$current_route = ( new RoutePlanner() )->plan_one( home_url( '/' ), $reference_url );
				if ( null === $current_route ) {
					return $url;
				}
				$current_directory = dirname( $current_route['path'] );
				$current_path      = '.' === $current_directory ? '' : $current_directory . '/';
				return $destination_base . '/' . $current_path . 'page/' . $paged . '/';
			}

			$static_path = '' === $query_path ? '' : $this->encode_path( $query_path ) . '/';
			if ( $paged > 1 ) {
				$static_path .= 'page/' . $paged . '/';
			}
			return $destination_base . '/' . $static_path;
		}

		if ( null !== $reference_url && ! str_starts_with( $url, '/' ) && ! preg_match( '#^[a-z][a-z0-9+.-]*:#i', $url ) ) {
			$url = $this->resolve_relative_url( $url, $reference_url );
		}

		$parts = UrlParser::parse( $url );
		if ( false === $parts ) {
			return $url;
		}
		if ( isset( $parts['scheme'] ) && ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return $url;
		}

		if ( ! UrlParser::is_same_site( $parts, $source ) ) {
			return $url;
		}

		$path       = UrlParser::strip_base_path( $parts['path'] ?? '/', $source['path'] ?? '' );
		$query_args = array();
		if ( isset( $parts['query'] ) ) {
			parse_str( $parts['query'], $query_args );
		}
		$resolved         = ( new QueryRouteMapper() )->resolve( $query_args );
		$paged            = $resolved['paged'];
		$query_route_path = $resolved['path'];
		if ( null !== $query_route_path ) {
			$path = '' === $query_route_path ? '/' : '/' . $this->encode_path( $query_route_path ) . '/';
		}

		$rewritten = $destination_base . '/' . ltrim( $path, '/' );
		if ( $paged > 1 && ( null !== $query_route_path || empty( $resolved['remaining'] ) ) ) {
			$rewritten = rtrim( $rewritten, '/' ) . '/page/' . $paged . '/';
		} elseif ( null === $query_route_path && isset( $parts['query'] ) ) {
			$rewritten .= '?' . $parts['query'];
		}
		if ( isset( $parts['fragment'] ) ) {
			$rewritten .= '#' . $parts['fragment'];
		}

		return $rewritten;
	}

	/**
	 * Writes a static route path as part of a URL, as WordPress's own pretty permalinks do for non-Latin slugs.
	 *
	 * @param string $path Decoded route path.
	 * @return string Percent-encoded path with its slashes kept.
	 */
	private function encode_path( string $path ): string {
		return implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
	}

	/**
	 * Resolves a relative URL against the source route before mapping it to the destination.
	 *
	 * @param string $url           Relative URL reference.
	 * @param string $reference_url Source route URL used as the document base.
	 * @return string Resolved root-relative URL.
	 */
	private function resolve_relative_url( string $url, string $reference_url ): string {
		$reference = UrlParser::parse( $url );
		$base      = UrlParser::parse( $reference_url );
		if ( false === $reference || false === $base ) {
			return $url;
		}

		// Resolve against the actual rendered route first; prefix rewriting happens after this browser-style path normalization.
		$resolved = UrlParser::resolve_path( $reference['path'] ?? '', $base['path'] ?? '/' );
		if ( isset( $reference['query'] ) ) {
			$resolved .= '?' . $reference['query'];
		}
		if ( isset( $reference['fragment'] ) ) {
			$resolved .= '#' . $reference['fragment'];
		}

		return $resolved;
	}

	/**
	 * Rewrites source-site URLs embedded in markup or code text, mapping the install path to the destination.
	 *
	 * Plain and JSON-escaped spellings are both matched, with either HTTP scheme.
	 *
	 * @param string               $text             Markup or code text.
	 * @param array<string, mixed> $source           Parsed WordPress site URL.
	 * @param string               $destination_base Destination URL without a trailing slash.
	 * @param bool                 $encoded           Whether percent-encoded origins should be replaced.
	 * @return string Text with source-site URLs rewritten.
	 */
	private function rewrite_embedded_source_origin( string $text, array $source, string $destination_base, bool $encoded = false ): string {
		$origin      = UrlParser::origin( $source );
		$source_path = isset( $source['path'] ) ? rtrim( $source['path'], '/' ) : '';
		if ( $encoded ) {
			// oEmbed URLs may carry the source page percent-encoded inside another URL's query string.
			if ( '' !== $source_path ) {
				$encoded_install_url = rawurlencode( $origin . $source_path );
				$text                = (string) preg_replace_callback(
					'~' . preg_quote( $encoded_install_url, '~' ) . '(?=%2f|%3f|%23|[&"\' ]|$)~i',
					static fn(): string => rawurlencode( $destination_base ),
					$text
				);
			}
			$encoded_origin = rawurlencode( $origin );
			$text           = (string) preg_replace_callback(
				'~' . preg_quote( $encoded_origin, '~' ) . '(?=%2f|%3f|%23|[&"\' ]|$)~i',
				static fn(): string => rawurlencode( $destination_base ),
				$text
			);
		}

		// The first slash is captured with however many backslashes escape it (`/`, `\/`, or `\\\/` for JSON inside JSON), and the rest must match it.
		$slash   = '\k<slash>';
		$install = '';
		foreach ( array_filter( explode( '/', $source_path ), 'strlen' ) as $segment ) {
			$install .= $slash . preg_quote( $segment, '~' );
		}
		// Stops `ex.test` matching `ex.test.evil` or another port, and `/blog` matching `/blogroll`; a sentence's final period is not part of the URL.
		$boundary = '(?![A-Za-z0-9_%:@\~-]|\.[A-Za-z0-9])';
		// The install path is optional so that a URL elsewhere on the host still moves to the destination.
		$pattern = '~(?i:https?):(?<slash>\\\\*+/)' . $slash . '(?i:' . preg_quote( UrlParser::authority( $source ), '~' ) . ')'
			. ( '' !== $install ? '(?:' . $install . $boundary . '|' . $boundary . ')' : $boundary ) . '~';

		return (string) preg_replace_callback(
			$pattern,
			// The destination keeps the escaping the source URL was written with.
			static fn( array $matches ): string => str_replace( '/', $matches['slash'], $destination_base ),
			$text
		);
	}

	/**
	 * Rewrites URLs in a srcset attribute while preserving descriptors.
	 *
	 * @param string               $srcset Source set value.
	 * @param array<string, mixed> $source Parsed source URL.
	 * @param string               $destination_base Destination URL without a trailing slash.
	 * @param string|null          $reference_url Source route used to resolve relative URLs.
	 * @return string Rewritten source set.
	 */
	private function rewrite_srcset( string $srcset, array $source, string $destination_base, ?string $reference_url = null ): string {
		// Commas are part of data URLs; leave this source set intact rather than corrupting its candidates.
		$candidates = Markup::parse_srcset( $srcset );
		if ( null === $candidates ) {
			return $srcset;
		}

		$entries = array();
		foreach ( $candidates as $candidate ) {
			$entries[] = $this->rewrite_url( $candidate['url'], $source, $destination_base, $reference_url ) . ( '' !== $candidate['descriptor'] ? ' ' . $candidate['descriptor'] : '' );
		}

		return implode( ', ', $entries );
	}

	/**
	 * Maps the site's primary feed discovery URLs to static XML aliases.
	 *
	 * @param string               $url URL declared by a feed-discovery link.
	 * @param array<string, mixed> $source Parsed source site URL.
	 * @param string               $destination_base Destination URL without a trailing slash.
	 * @param string[]|null        $available_feed_aliases Feed XML aliases that will be present in output.
	 * @return string|null Rewritten static feed URL, or null for unsupported feeds.
	 */
	private function rewrite_feed_url( string $url, array $source, string $destination_base, ?array $available_feed_aliases = null ): ?string {
		$parts = UrlParser::parse( $url );
		if ( false === $parts || ! UrlParser::is_same_site( $parts, $source ) ) {
			return $this->rewrite_url( $url, $source, $destination_base );
		}

		$feeds          = RoutePlanner::FEED_ALIASES;
		$trimmed_path   = trim( UrlParser::strip_base_path( $parts['path'] ?? '/', $source['path'] ?? '' ), '/' );
		$query          = array();
		$feed_parameter = '';
		if ( isset( $parts['query'] ) ) {
			parse_str( $parts['query'], $query );
			$feed_parameter = (string) ( $query['feed'] ?? '' );
		}
		// Any other argument asks for a narrower feed, such as one post type's or category's, which is not exported.
		if ( array() !== array_diff( array_keys( $query ), array( 'feed' ) ) ) {
			return null;
		}
		// A query-style feed on the home page (`/?feed=atom`) is the same feed as `/feed/`.
		if ( '' === $trimmed_path && '' !== $feed_parameter ) {
			$trimmed_path = 'feed';
		}
		// Only `/feed/` and `/feed/<format>/` for a supported format have static aliases.
		if ( ! isset( $feeds[ $feed_parameter ] ) || ! preg_match( '#^feed(?:/([a-z0-9]+))?$#', $trimmed_path, $matches ) || ! isset( $feeds[ $matches[1] ?? '' ] ) ) {
			return null;
		}

		$path_format = $matches[1] ?? '';
		if ( in_array( $feed_parameter, array( 'rss', 'rdf', 'atom' ), true ) ) {
			$format = $feed_parameter;
		} elseif ( '' === $path_format ) {
			$format = '';
		} elseif ( '' !== $feed_parameter ) {
			$format = $feed_parameter;
		} else {
			$format = $path_format;
		}
		$filename = $feeds[ $format ];
		if ( null !== $available_feed_aliases && ! in_array( $filename, $available_feed_aliases, true ) ) {
			return null;
		}

		return $destination_base . '/' . $filename;
	}
}
