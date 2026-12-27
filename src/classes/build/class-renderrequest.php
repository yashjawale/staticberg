<?php
/**
 * Keeps password-protected content out of the pages a build renders.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

use Staticberg\Traits\Singleton;

/**
 * Narrows what WordPress queries while it answers a build's own requests.
 *
 * Protected posts are not exported, but WordPress still names them in listings, feeds, and previous/next links.
 * Visitors of the authoring site are not affected. A request from anyone else that carries the header only gets
 * less than usual, so it needs no secret.
 */
final class RenderRequest {
	use Singleton;

	/** Request header that marks a build's render request. */
	public const HEADER = 'X-Staticberg-Render';

	/**
	 * Adds the query filters when this request renders a page for a build.
	 */
	public function register_hooks(): void {
		if ( ! isset( $_SERVER['HTTP_X_STATICBERG_RENDER'] ) ) {
			return;
		}
		add_action( 'pre_get_posts', array( $this, 'exclude_protected_posts' ) );
		// These queries are written by hand in core and do not pass through `pre_get_posts`.
		add_filter( 'get_previous_post_where', array( $this, 'exclude_from_adjacent_post' ) );
		add_filter( 'get_next_post_where', array( $this, 'exclude_from_adjacent_post' ) );
		add_filter( 'getarchives_where', array( $this, 'exclude_from_archives' ) );
		add_filter( 'the_comments', array( $this, 'exclude_comments' ) );
		if ( SiteSearch::is_enabled() ) {
			SearchPage::get_instance()->register_hooks();
		}
	}

	/**
	 * Leaves protected posts out of a post query, including listings, feeds, page lists, and sitemaps.
	 *
	 * @param \WP_Query $query Query about to run.
	 */
	public function exclude_protected_posts( \WP_Query $query ): void {
		$query->set( 'has_password', false );
	}

	/**
	 * Leaves protected posts out of previous and next post links.
	 *
	 * @param string $where WHERE clause of core's query, which names the posts table `p`.
	 * @return string Narrowed clause.
	 */
	public function exclude_from_adjacent_post( string $where ): string {
		return $where . " AND p.post_password = ''";
	}

	/**
	 * Leaves protected posts out of the Archives block and its post counts.
	 *
	 * @param string $where WHERE clause of core's query.
	 * @return string Narrowed clause.
	 */
	public function exclude_from_archives( string $where ): string {
		return $where . " AND post_password = ''";
	}

	/**
	 * Drops comments on protected posts, whose titles a recent-comments list would otherwise name.
	 *
	 * @param array<int, mixed> $comments Comments a query found.
	 * @return array<int, mixed> Comments on unprotected posts.
	 */
	public function exclude_comments( array $comments ): array {
		return array_values(
			array_filter(
				$comments,
				static fn( mixed $comment ): bool => ! $comment instanceof \WP_Comment || '' === (string) get_post_field( 'post_password', (int) $comment->comment_post_ID )
			)
		);
	}
}
