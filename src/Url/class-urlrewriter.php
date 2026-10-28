<?php
/**
 * Rewrites rendered HTML URLs for a static deployment base URL.
 *
 * @package Staticberg
 */

namespace Staticberg\Url;

use Staticberg\Assets\CssReferenceExtractor;
use Staticberg\Build\RenderException;
use Staticberg\Routing\QueryRouteMapper;
use Staticberg\Routing\RoutePlanner;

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
		$source      = UrlParser::parse( $source_url );
		$destination = UrlParser::parse( $destination_url );

		if ( ! is_array( $source ) || ! is_array( $destination ) || empty( $source['host'] ) || empty( $destination['host'] ) || empty( $destination['scheme'] ) ) {
			throw new RenderException( 'The source or destination URL is invalid.', 6 );
		}

		$previous = libxml_use_internal_errors( true );
		$document = new \DOMDocument( '1.0', 'UTF-8' );
		$loaded   = $document->loadHTML( $html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( ! $loaded ) {
			throw new RenderException( 'The rendered homepage could not be parsed as HTML.', 7 );
		}

		// Removing unsupported feed links mutates the DOM, so iterate a snapshot instead of its live node list.
		$destination_base = rtrim( $destination_url, '/' );
		$elements         = iterator_to_array( $document->getElementsByTagName( '*' ) );
		foreach ( $elements as $element ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement exposes the native tagName property in camelCase.
			$tag_name = strtolower( $element->tagName );
			// Feed link rel and MIME type must both identify an alternate RSS/Atom/RDF resource.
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
			if ( 'meta' === $tag_name && $element->hasAttribute( 'content' ) ) {
				$metadata_name = $element->getAttribute( 'property' );
				if ( '' === $metadata_name ) {
					$metadata_name = $element->getAttribute( 'name' );
				}
				$metadata_name = strtolower( $metadata_name );
				if ( in_array( $metadata_name, array( 'og:image', 'og:image:url', 'og:image:secure_url', 'twitter:image', 'twitter:image:src' ), true ) ) {
					$element->setAttribute( 'content', $this->rewrite_url( $element->getAttribute( 'content' ), $source, $destination_base, $reference_url ) );
				}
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
		$source      = UrlParser::parse( $source_url );
		$destination = UrlParser::parse( $destination_url );
		if ( ! is_array( $source ) || ! is_array( $destination ) || empty( $source['host'] ) || empty( $destination['host'] ) || empty( $destination['scheme'] ) ) {
			throw new RenderException( 'The source or destination URL is invalid.', 6 );
		}

		$previous = libxml_use_internal_errors( true );
		$document = new \DOMDocument( '1.0', 'UTF-8' );
		$loaded   = $document->loadXML( $xml, LIBXML_NONET | LIBXML_NOBLANKS );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $loaded ) {
			throw new RenderException( 'The rendered XML could not be parsed for URL rewriting.', 28 );
		}

		$xpath = new \DOMXPath( $document );
		// Namespace-independent selection lets RSS, Atom, and sitemap XML share the same rewrite pass.
		foreach ( $xpath->query( '//*[local-name()="encoded" or local-name()="description" or local-name()="summary" or local-name()="content"]' ) as $content ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native nodeValue property in camelCase.
			$content->nodeValue = $this->rewrite_embedded_html( $content->nodeValue, $source_url, $destination_url, $reference_url, $available_feed_aliases );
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
				$node_value = $this->rewrite_url( $node_value, $source, rtrim( $destination_url, '/' ) );
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native nodeValue property in camelCase.
				$node->nodeValue = $node_value;
				continue;
			}
			if ( XML_ELEMENT_NODE === $node_type ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement exposes the native camelCase localName property.
				if ( 'guid' === $node->localName && 'false' === strtolower( $node->getAttribute( 'isPermaLink' ) ) ) {
					continue;
				}
				// Feed XML discovery applies to self/alternate links with an RSS, Atom, or RDF MIME type.
				$is_feed_link = $node->hasAttribute( 'rel' )
				&& preg_match( '/(?:^|\s)(?:self|alternate)(?:\s|$)/i', $node->getAttribute( 'rel' ) )
				&& preg_match( '#(?:rss|atom|rdf)\+xml#i', $node->getAttribute( 'type' ) );
				foreach ( array( 'href', 'url', 'src' ) as $attribute ) {
					if ( $node->hasAttribute( $attribute ) ) {
						$rewrite = 'href' === $attribute && $is_feed_link
							? $this->rewrite_feed_url( $node->getAttribute( $attribute ), $source, rtrim( $destination_url, '/' ), $available_feed_aliases )
							: $this->rewrite_url( $node->getAttribute( $attribute ), $source, rtrim( $destination_url, '/' ), $reference_url );
						if ( null === $rewrite ) {
							// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes its native parentNode property in camelCase.
							$node->parentNode?->removeChild( $node );
							break;
						}
						$node->setAttribute( $attribute, $rewrite );
					}
				}
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native nodeValue property in camelCase.
				$node_value = trim( $node->nodeValue );
				$node_value = $this->rewrite_url( $node_value, $source, rtrim( $destination_url, '/' ) );
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native nodeValue property in camelCase.
				$node->nodeValue = $node_value;
				continue;
			}
		}
		foreach ( $xpath->query( '//processing-instruction("xml-stylesheet")' ) as $processing_instruction ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes the native parentNode property in camelCase.
			$processing_instruction->parentNode->removeChild( $processing_instruction );
		}

		$rewritten = $this->rewrite_embedded_source_origin( (string) $document->saveXML(), $source, rtrim( $destination_url, '/' ), true );
		if ( function_exists( 'site_url' ) ) {
			$installation = UrlParser::parse( site_url( '/' ) );
			if ( is_array( $installation ) && ! empty( $installation['host'] ) ) {
				$rewritten = $this->rewrite_embedded_source_origin( $rewritten, $installation, rtrim( $destination_url, '/' ), true );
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
		$previous  = libxml_use_internal_errors( true );
		$document  = new \DOMDocument( '1.0', 'UTF-8' );
		$loaded    = $document->loadHTML( $rewritten, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $loaded ) {
			throw new RenderException( 'Embedded feed content could not be parsed after rewriting.', 33 );
		}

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
		$source      = UrlParser::parse( $source_url );
		$destination = UrlParser::parse( $destination_url );
		if ( ! is_array( $source ) || ! is_array( $destination ) || empty( $source['host'] ) || empty( $destination['host'] ) || empty( $destination['scheme'] ) ) {
			throw new RenderException( 'The source or destination URL is invalid.', 6 );
		}

		// Rewrite absolute HTTP(S) links in plain text, stopping before markup and whitespace delimiters.
		$rewritten        = (string) preg_replace_callback(
			'#https?://[^\s<>"\']+#i',
			function ( array $matches ) use ( $source, $destination_url ): string {
				return $this->rewrite_url( $matches[0], $source, rtrim( $destination_url, '/' ) );
			},
			$text
		);
		$destination_path = rtrim( $destination['path'] ?? '', '/' );
		$source_path      = rtrim( $source['path'] ?? '', '/' );

		// Robots directives are remapped only when their path belongs to the source site.
		return (string) preg_replace_callback(
			'/^(Allow|Disallow):[ \t]*(\/\S*)[ \t]*$/mi',
			static function ( array $matches ) use ( $destination_path, $source_path ): string {
				$path = $matches[2];
				if ( '' !== $source_path && ( $path === $source_path || str_starts_with( $path, $source_path . '/' ) ) ) {
					$path = substr( $path, strlen( $source_path ) );
				}
				$path = $destination_path . '/' . ltrim( $path, '/' );
				if ( '/' === $path ) {
					$path = '/';
				}
				return $matches[1] . ': ' . $path;
			},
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
		$source      = UrlParser::parse( $source_url );
		$destination = UrlParser::parse( $destination_url );
		if ( ! is_array( $source ) || ! is_array( $destination ) || empty( $source['host'] ) || empty( $destination['host'] ) || empty( $destination['scheme'] ) ) {
			throw new RenderException( 'The source or destination URL is invalid.', 6 );
		}

		foreach ( ( new CssReferenceExtractor() )->extract( $css ) as $url ) {
			$parts = UrlParser::parse( $url );
			if ( false === $parts || ( ! isset( $parts['scheme'], $parts['host'] ) && ! str_starts_with( $url, '/' ) && null === $reference_url ) ) {
				continue;
			}
			$rewritten = $this->rewrite_url( $url, $source, rtrim( $destination_url, '/' ), $reference_url );
			if ( $rewritten !== $url ) {
				// Match the complete CSS URL token; a plain substring replacement can corrupt similarly named assets.
				$pattern = '#(?<=[("\'])' . preg_quote( $url, '#' ) . '(?=["\')\s])#';
				$css     = (string) preg_replace( $pattern, $rewritten, $css );
			}
		}
		$css = $this->rewrite_embedded_source_origin( $css, $source, rtrim( $destination_url, '/' ) );

		return $css;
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
			$paged = isset( $query_args['paged'] ) && ctype_digit( (string) $query_args['paged'] ) && (int) $query_args['paged'] > 1
				? (int) $query_args['paged']
				: 0;
			unset( $query_args['paged'] );
			$query_path = ( new QueryRouteMapper() )->map( $query_args );
			if ( null === $query_path ) {
				if ( $paged <= 1 || ! empty( $query_args ) || null === $reference_url ) {
					return $url;
				}
				try {
					$current_route = ( new RoutePlanner() )->plan( home_url( '/' ), array( $reference_url ) )[0] ?? null;
				} catch ( RenderException $exception ) {
					$current_route = null;
				}
				if ( null === $current_route ) {
					return $url;
				}
				$current_directory = dirname( $current_route['path'] );
				$current_path      = '.' === $current_directory ? '' : $current_directory . '/';
				return rtrim( $destination_base, '/' ) . '/' . $current_path . 'page/' . $paged . '/';
			}

			$static_path = '' === $query_path ? '' : $query_path . '/';
			if ( $paged > 1 ) {
				$static_path .= 'page/' . $paged . '/';
			}
			return rtrim( $destination_base, '/' ) . '/' . $static_path;
		}

		// A URI scheme marks an already absolute URL, which must not be resolved relative to the page.
		// A URI scheme marks an absolute reference, which must not be resolved against the current page.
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

		if ( ! $this->is_local_url( $parts, $source ) ) {
			return $url;
		}

		$source_path = isset( $source['path'] ) ? rtrim( $source['path'], '/' ) : '';
		$path        = $parts['path'] ?? '/';
		if ( '' !== $source_path && ( $path === $source_path || str_starts_with( $path, $source_path . '/' ) ) ) {
			$path = substr( $path, strlen( $source_path ) );
			if ( '' === $path ) {
				$path = '/';
			}
		}
		$query_args = array();
		if ( isset( $parts['query'] ) ) {
			parse_str( $parts['query'], $query_args );
		}
		$paged = isset( $query_args['paged'] ) && ctype_digit( (string) $query_args['paged'] ) && (int) $query_args['paged'] > 1
			? (int) $query_args['paged']
			: 0;
		unset( $query_args['paged'] );
		$query_route_path = ( new QueryRouteMapper() )->map( $query_args );
		if ( null !== $query_route_path ) {
			$path = '' === $query_route_path ? '/' : '/' . $query_route_path . '/';
		}

		$rewritten = $destination_base . '/' . ltrim( $path, '/' );
		if ( $paged > 1 && ( null !== $query_route_path || empty( $query_args ) ) ) {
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
	 * Checks whether a parsed URL targets the WordPress site.
	 *
	 * @param array<string, mixed> $url    Parsed URL to check.
	 * @param array<string, mixed> $source Parsed WordPress site URL.
	 * @return bool Whether the URL is local or relative.
	 */
	private function is_local_url( array $url, array $source ): bool {
		if ( ! isset( $url['host'] ) ) {
			return true;
		}

		if ( strtolower( $url['host'] ) !== strtolower( $source['host'] ) ) {
			return false;
		}

		// Scheme differences alone do not make a same-host resource external; explicit port differences still do.
		if ( isset( $url['port'], $source['port'] ) ) {
			return (int) $url['port'] === (int) $source['port'];
		}

		return ! isset( $url['port'] ) && ! isset( $source['port'] );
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
		$base_path = $base['path'] ?? '/';
		$directory = str_ends_with( $base_path, '/' ) ? $base_path : dirname( $base_path ) . '/';
		$segments  = array_values( array_filter( explode( '/', trim( $directory, '/' ) ), 'strlen' ) );
		foreach ( explode( '/', $reference['path'] ?? '' ) as $segment ) {
			$decoded_segment = rawurldecode( $segment );
			if ( '' === $decoded_segment || '.' === $decoded_segment ) {
				continue;
			}
			if ( '..' === $decoded_segment ) {
				array_pop( $segments );
				continue;
			}
			$segments[] = $segment;
		}

		$resolved = '/' . implode( '/', $segments );
		if ( str_ends_with( $reference['path'] ?? '', '/' ) && ! str_ends_with( $resolved, '/' ) ) {
			$resolved .= '/';
		}
		if ( isset( $reference['query'] ) ) {
			$resolved .= '?' . $reference['query'];
		}
		if ( isset( $reference['fragment'] ) ) {
			$resolved .= '#' . $reference['fragment'];
		}

		return $resolved;
	}

	/**
	 * Rewrites exact source-origin references embedded in markup or code text.
	 *
	 * @param string               $text             Markup or code text.
	 * @param array<string, mixed> $source           Parsed WordPress site URL.
	 * @param string               $destination_base Destination URL without a trailing slash.
	 * @param bool                 $encoded           Whether percent-encoded origins should be replaced.
	 * @return string Text with exact source-origin references rewritten.
	 */
	private function rewrite_embedded_source_origin( string $text, array $source, string $destination_base, bool $encoded = false ): string {
		$origin      = $source['scheme'] . '://' . $source['host'] . ( isset( $source['port'] ) ? ':' . $source['port'] : '' );
		$source_path = isset( $source['path'] ) ? rtrim( $source['path'], '/' ) : '';
		if ( $encoded ) {
			// oEmbed URLs may carry the source page percent-encoded inside another URL's query string.
			if ( '' !== $source_path ) {
				// Encoded URL boundaries prevent replacing an origin that prefixes a different value.
				$encoded_install_url = rawurlencode( $origin . $source_path );
				$text                = (string) preg_replace_callback(
					'~' . preg_quote( $encoded_install_url, '~' ) . '(?=%2f|%3f|%23|[&"\' ]|$)~i',
					static fn(): string => rawurlencode( $destination_base ),
					$text
				);
			}
			// Also handle encoded origins without an install path, respecting URL-component boundaries.
			$encoded_origin = rawurlencode( $origin );
			$text           = (string) preg_replace_callback(
				'~' . preg_quote( $encoded_origin, '~' ) . '(?=%2f|%3f|%23|[&"\' ]|$)~i',
				static fn(): string => rawurlencode( $destination_base ),
				$text
			);
		}

		// Replace the literal origin only when followed by a URL or markup boundary.
		return (string) preg_replace_callback(
			'~' . preg_quote( $origin, '~' ) . '(?=[/?#\s"\'<>)]|$)~i',
			static fn(): string => $destination_base,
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
		if ( preg_match( '/(?:^|,)\s*data:/i', $srcset ) ) {
			return $srcset;
		}

		$entries = array();
		// Split non-data candidates, then preserve each descriptor while rewriting its URL.
		foreach ( explode( ',', $srcset ) as $candidate ) {
			$parts = preg_split( '/\s+/', trim( $candidate ), 2 );
			if ( empty( $parts[0] ) ) {
				continue;
			}
			$entries[] = $this->rewrite_url( $parts[0], $source, $destination_base, $reference_url ) . ( isset( $parts[1] ) ? ' ' . $parts[1] : '' );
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
		if ( false === $parts || ! $this->is_local_url( $parts, $source ) ) {
			return $this->rewrite_url( $url, $source, $destination_base );
		}

		$source_path = isset( $source['path'] ) ? rtrim( $source['path'], '/' ) : '';
		$path        = $parts['path'] ?? '/';
		if ( '' !== $source_path && ( $path === $source_path || str_starts_with( $path, $source_path . '/' ) ) ) {
			$path = substr( $path, strlen( $source_path ) );
		}
		$trimmed_path   = trim( $path, '/' );
		$path           = '' === $trimmed_path ? '/' : '/' . $trimmed_path . '/';
		$query          = array();
		$feed_parameter = '';
		if ( isset( $parts['query'] ) ) {
			parse_str( $parts['query'], $query );
			$feed_parameter = (string) ( $query['feed'] ?? '' );
		}

		if ( '/' === $path && '' !== $feed_parameter ) {
			$path = '/feed/';
		}
		if ( ! in_array( $feed_parameter, array( '', 'rss2', 'rss', 'rdf', 'atom' ), true ) ) {
			return null;
		}
		if ( ! in_array( $path, array( '/feed/', '/feed/rss2/', '/feed/rss/', '/feed/rdf/', '/feed/atom/' ), true ) ) {
			return null;
		}

		$basename = basename( rtrim( $path, '/' ) );
		if ( in_array( $feed_parameter, array( 'rss', 'rdf', 'atom' ), true ) ) {
			$format = $feed_parameter;
		} elseif ( 'feed' === $basename ) {
			$format = 'default';
		} elseif ( '' !== $feed_parameter ) {
			$format = $feed_parameter;
		} else {
			$format = $basename;
		}
		$filename = match ( $format ) {
			'atom' => 'feed-atom.xml',
			'rdf' => 'feed-rdf.xml',
			'rss' => 'feed-rss.xml',
			'rss2' => 'feed-rss2.xml',
			default => 'feed.xml',
		};
		if ( null !== $available_feed_aliases && ! in_array( $filename, $available_feed_aliases, true ) ) {
			return null;
		}

		return $destination_base . '/' . $filename;
	}
}
