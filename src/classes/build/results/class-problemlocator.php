<?php
/**
 * Finds what to edit to fix a problem.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Source\DocsPostType;

/**
 * Follows the block markup a page was made from: its template, template parts, menus, patterns, and content.
 *
 * A location is only reported when the offending address or block is found in that markup, so a problem from
 * theme PHP or a plugin has none.
 */
final class ProblemLocator {
	/** How deep references between parts and patterns are followed. */
	private const MAX_DEPTH = 6;

	/**
	 * What each page shows, by output path.
	 *
	 * @var array<string, array{type: string, id: int, taxonomy?: string, post_type?: string}>
	 */
	private array $sources;

	/**
	 * Creates a locator for one build.
	 *
	 * @param array<string, array{type: string, id: int, taxonomy?: string, post_type?: string}> $sources What each page shows, by output path.
	 */
	public function __construct( array $sources ) {
		$this->sources = $sources;
	}

	/**
	 * Finds where a problem comes from.
	 *
	 * @param array{code: string, target: string, routes: list<string>} $group Problem from {@see BuildResults::group()}.
	 * @return array{type: string, id: int|string, title: string}|null `post`, `wp_template`, `wp_template_part`, `wp_navigation`, or `wp_block`; null when unknown.
	 */
	public function locate( array $group ): ?array {
		$route   = $group['routes'][0] ?? '';
		$pattern = $this->needle( $group['code'], $group['target'] );
		if ( null === $pattern ) {
			// A page that could not be rendered is its own location.
			return $this->post_location( $route );
		}
		// The first template in the hierarchy that exists is the one WordPress used.
		$template = $this->templates_for( $route )[0] ?? null;
		$found    = null === $template ? null : $this->search( (string) $template->content, $pattern, $this->template_location( $template ), $route, 0 );
		if ( null !== $found ) {
			return $found;
		}

		// Archives and listings show posts' own content, so look in the posts, those of the affected pages first.
		foreach ( array_merge( $group['routes'], array_keys( $this->sources ) ) as $candidate ) {
			$post = $this->post_location( $candidate );
			if ( null !== $post && preg_match( $pattern, (string) get_post_field( 'post_content', (int) $post['id'] ) ) ) {
				return $post;
			}
		}

		return null;
	}

	/**
	 * Builds the pattern that marks a problem's cause in block markup.
	 *
	 * @param string $code   Problem code.
	 * @param string $target Address that is wrong.
	 * @return string|null Regular expression, or null for problems that are not found in markup.
	 */
	private function needle( string $code, string $target ): ?string {
		if ( 'unsupported_search_link' === $code ) {
			return '#<!--\s*wp:search\b|name=["\']s["\']#';
		}
		if ( 'unsupported_independent_pagination' === $code ) {
			return '#<!--\s*wp:query-pagination\b#';
		}
		if ( 'login_form_removed' === $code ) {
			return '#<!--\s*wp:loginout\b#';
		}
		if ( 'archive_dropdown_removed' === $code ) {
			return '#<!--\s*wp:archives\b#';
		}
		if ( 'category_dropdown_removed' === $code ) {
			return '#<!--\s*wp:categories\b#';
		}
		if ( 'comment_form_removed' === $code ) {
			return '#<!--\s*wp:post-comments-form\b#';
		}
		if ( 'unsupported_multipage_content' === $code ) {
			return '#<!--nextpage-->#';
		}
		$path = (string) preg_replace( '/[?#].*$/', '', $target );
		if ( '' === $path || '/' === $path || in_array( $code, array( 'unexpected_status', 'render_request_failed', 'unsupported_content_type', 'response_too_large', 'empty_response', 'invalid_html', 'invalid_xml', 'missing_page' ), true ) ) {
			return null;
		}
		$extension = pathinfo( $path, PATHINFO_EXTENSION );
		if ( '' !== $extension && ! str_ends_with( $path, '/' ) ) {
			// Files are matched by name, whatever size of an image the markup asks for.
			return '#' . preg_quote( pathinfo( $path, PATHINFO_FILENAME ), '#' ) . '(?:-\d+x\d+)?\.' . preg_quote( $extension, '#' ) . '#';
		}
		$home = preg_quote( untrailingslashit( home_url() ), '#' );

		// The address as a whole value, written relative to the site or with its URL.
		return '#(?:["\'(]|' . $home . ')' . preg_quote( untrailingslashit( $path ), '#' ) . '/?(?=["\'?\#)\s]|$)#';
	}

	/**
	 * Looks for a problem in markup and everything it includes.
	 *
	 * @param string                                             $content  Block markup.
	 * @param string                                             $pattern  Regular expression from {@see self::needle()}.
	 * @param array{type: string, id: int|string, title: string} $location What editing this markup means.
	 * @param string                                             $route    Page being looked at.
	 * @param int                                                $depth    References followed so far.
	 * @return array{type: string, id: int|string, title: string}|null Where the cause is.
	 */
	private function search( string $content, string $pattern, array $location, string $route, int $depth ): ?array {
		if ( preg_match( $pattern, $content ) ) {
			return $location;
		}
		if ( $depth >= self::MAX_DEPTH ) {
			return null;
		}
		foreach ( $this->references( parse_blocks( $content ), $location, $route ) as $reference ) {
			$found = $this->search( $reference['content'], $pattern, $reference['location'], $route, $depth + 1 );
			if ( null !== $found ) {
				return $found;
			}
		}

		return null;
	}

	/**
	 * Lists the markup that blocks include from elsewhere.
	 *
	 * @param array<int, array<string, mixed>>                   $blocks   Parsed blocks.
	 * @param array{type: string, id: int|string, title: string} $location What the blocks belong to.
	 * @param string                                             $route    Page being looked at.
	 * @return list<array{content: string, location: array{type: string, id: int|string, title: string}}> Included markup.
	 */
	private function references( array $blocks, array $location, string $route ): array {
		$references = array();
		foreach ( $blocks as $block ) {
			$attributes = (array) $block['attrs'];
			if ( 'core/template-part' === $block['blockName'] && isset( $attributes['slug'] ) ) {
				$part = get_block_template( get_stylesheet() . '//' . $attributes['slug'], 'wp_template_part' );
				if ( null !== $part ) {
					$references[] = array(
						'content'  => (string) $part->content,
						'location' => $this->template_location( $part ),
					);
				}
			} elseif ( 'core/pattern' === $block['blockName'] && isset( $attributes['slug'] ) ) {
				// A theme's pattern is edited through whatever includes it.
				$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( (string) $attributes['slug'] );
				if ( isset( $pattern['content'] ) ) {
					$references[] = array(
						'content'  => (string) $pattern['content'],
						'location' => $location,
					);
				}
			} elseif ( 'core/navigation' === $block['blockName'] ) {
				$menu = isset( $attributes['ref'] ) ? get_post( (int) $attributes['ref'] ) : $this->default_menu();
				if ( $menu instanceof \WP_Post ) {
					$references[] = array(
						'content'  => $menu->post_content,
						'location' => $this->record_location( $menu ),
					);
				}
			} elseif ( 'core/block' === $block['blockName'] && isset( $attributes['ref'] ) ) {
				$pattern = get_post( (int) $attributes['ref'] );
				if ( $pattern instanceof \WP_Post ) {
					$references[] = array(
						'content'  => $pattern->post_content,
						'location' => $this->record_location( $pattern ),
					);
				}
			} elseif ( 'core/post-content' === $block['blockName'] ) {
				$post = $this->post_location( $route );
				if ( null !== $post ) {
					$references[] = array(
						'content'  => (string) get_post_field( 'post_content', (int) $post['id'] ),
						'location' => $post,
					);
				}
			}
			array_push( $references, ...$this->references( (array) $block['innerBlocks'], $location, $route ) );
		}

		return $references;
	}

	/**
	 * Finds the templates WordPress could have used for a page, the preferred one first.
	 *
	 * @param string $route Output path.
	 * @return \WP_Block_Template[] Existing templates.
	 */
	private function templates_for( string $route ): array {
		$source = $this->sources[ $route ] ?? null;
		$post   = null === $source || 'post' !== $source['type'] ? null : get_post( $source['id'] );
		$chosen = '';
		$prefix = '';
		if ( '404.html' === $route ) {
			$slug = '404';
		} elseif ( null !== $source && 'term' === $source['type'] ) {
			$taxonomy = $source['taxonomy'] ?? '';
			$term     = get_term( $source['id'], $taxonomy );
			$slug     = match ( $taxonomy ) {
				'category' => 'category',
				'post_tag' => 'tag',
				// WordPress derives the taxonomy's own template and the generic ones from the term's.
				default    => 'taxonomy-' . $taxonomy . ( $term instanceof \WP_Term ? '-' . $term->slug : '' ),
			};
		} elseif ( null !== $source && 'archive' === $source['type'] ) {
			$prefix = 'archive';
			$slug   = 'archive-' . ( $source['post_type'] ?? '' );
		} elseif ( 'index.html' === $route ) {
			$slug = 'front-page';
		} elseif ( null === $post || (int) get_option( 'page_for_posts' ) === $post->ID ) {
			$slug = 'home';
		} else {
			$prefix = 'page' === $post->post_type ? 'page' : 'single-' . $post->post_type;
			$slug   = $prefix . '-' . $post->post_name;
			$chosen = (string) get_page_template_slug( $post );
		}
		// WordPress's own order does not know the template chosen for one post, which comes before all others.
		$hierarchy = array_values( array_filter( array( $chosen, ...get_template_hierarchy( $slug, false, $prefix ) ) ) );
		$found     = get_block_templates( array( 'slug__in' => $hierarchy ) );
		$position  = array_flip( $hierarchy );
		usort( $found, static fn( \WP_Block_Template $a, \WP_Block_Template $b ): int => ( $position[ $a->slug ] ?? PHP_INT_MAX ) <=> ( $position[ $b->slug ] ?? PHP_INT_MAX ) );

		return $found;
	}

	/**
	 * Returns the menu a Navigation block without a chosen one shows.
	 *
	 * @return \WP_Post|null Newest published menu.
	 */
	private function default_menu(): ?\WP_Post {
		$menus = get_posts(
			array(
				'post_type'   => 'wp_navigation',
				'post_status' => 'publish',
				'numberposts' => 1,
				'orderby'     => 'date',
				'order'       => 'DESC',
			)
		);

		return $menus[0] ?? null;
	}

	/**
	 * Describes the post a page shows.
	 *
	 * @param string $route Output path.
	 * @return array{type: string, id: int, title: string}|null Location, or null for a page that shows no single post.
	 */
	private function post_location( string $route ): ?array {
		$source = $this->sources[ $route ] ?? null;
		$post   = null !== $source && 'post' === $source['type'] ? get_post( $source['id'] ) : null;
		if ( null === $post ) {
			return null;
		}

		return array(
			// Markdown documents are edited in the repository, not in WordPress.
			'type'  => DocsPostType::NAME === $post->post_type ? DocsPostType::NAME : 'post',
			'id'    => $post->ID,
			'title' => wp_specialchars_decode( $post->post_title, ENT_QUOTES ),
		);
	}

	/**
	 * Describes a template or template part.
	 *
	 * @param \WP_Block_Template $template Template or part.
	 * @return array{type: string, id: string, title: string} Location.
	 */
	private function template_location( \WP_Block_Template $template ): array {
		return array(
			'type'  => $template->type,
			'id'    => $template->id,
			'title' => wp_specialchars_decode( $template->title ? $template->title : $template->slug, ENT_QUOTES ),
		);
	}

	/**
	 * Describes a menu or synced pattern.
	 *
	 * @param \WP_Post $post Menu or pattern record.
	 * @return array{type: string, id: int, title: string} Location.
	 */
	private function record_location( \WP_Post $post ): array {
		return array(
			'type'  => $post->post_type,
			'id'    => $post->ID,
			'title' => wp_specialchars_decode( $post->post_title, ENT_QUOTES ),
		);
	}
}
