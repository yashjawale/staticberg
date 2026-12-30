<?php
/**
 * Tests for removing controls that need WordPress.
 *
 * @package Staticberg\Tests
 */

use PHPUnit\Framework\TestCase;
use Staticberg\Build\ServerControlRemover;

/**
 * Checks which forms and controls leave a rendered page.
 */
final class ServerControlRemoverTest extends TestCase {
	/**
	 * Removes a comment form with its wrapper, reply links, and the reply script, and keeps the comments.
	 */
	public function test_removes_comment_form_and_reply_links(): void {
		$html = '<html><body><p>Existing comment</p><div class="wp-block-comment-reply-link"><a class="comment-reply-link" href="?replytocom=1#respond">Reply</a></div>'
			. '<div id="respond" class="comment-respond"><h3>Leave a Reply</h3><form action="https://example.test/wp-comments-post.php" method="post"><textarea></textarea></form></div>'
			. '<script id="comment-reply-js" src="https://example.test/wp-includes/js/comment-reply.min.js"></script></body></html>'; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Fixture of rendered markup, not an enqueue.

		$codes = ( new ServerControlRemover() )->remove( $html, 'https://example.test/' );

		$this->assertSame( array( 'comment_form_removed' ), $codes );
		$this->assertStringContainsString( 'Existing comment', $html );
		foreach ( array( 'Leave a Reply', '<form', 'Reply</a>', 'comment-reply' ) as $gone ) {
			$this->assertStringNotContainsString( $gone, $html );
		}
	}

	/**
	 * Removes the login block's form and the archives dropdown with their wrappers.
	 */
	public function test_removes_login_form_and_archive_dropdown(): void {
		$html = '<html><body><div class="logged-out has-login-form wp-block-loginout"><form action="https://example.test/blog/wp-login.php" method="post"></form></div>'
			. '<div class="wp-block-archives-dropdown wp-block-archives"><label for="a">Archives</label><select id="a" name="archive-dropdown"></select><script>go()</script></div></body></html>';

		$codes = ( new ServerControlRemover() )->remove( $html, 'https://example.test/blog/' );

		$this->assertSame( array( 'login_form_removed', 'archive_dropdown_removed' ), $codes );
		foreach ( array( 'wp-block-loginout', 'wp-block-archives-dropdown', '<form', '<select', 'go()' ) as $gone ) {
			$this->assertStringNotContainsString( $gone, $html );
		}
	}

	/**
	 * Removes the Categories block and widget dropdowns, and the parts of a widget shown without its wrapper.
	 */
	public function test_removes_category_dropdowns(): void {
		$html = '<html><body><div class="wp-block-categories-dropdown wp-block-categories"><label for="b">Categories</label><select id="b" name="category_name"></select><script>block()</script></div>'
			. '<section class="widget widget_categories"><h2>Classic title</h2><form action="https://example.test" method="get"><select name=\'cat\'></select></form><script>widget()</script></section>'
			. '<div class="legacy"><form action="https://example.test" method="get"><select name="cat"></select></form><script>//# sourceURL=WP_Widget_Categories%3A%3Awidget</script>'
			. '<label for="d">Month</label><select id="d" name="archive-dropdown"></select><script>//# sourceURL=WP_Widget_Archives%3A%3Awidget</script><script>keep()</script></div></body></html>';

		$codes = ( new ServerControlRemover() )->remove( $html, 'https://example.test/' );

		$this->assertSame( array( 'category_dropdown_removed', 'archive_dropdown_removed' ), $codes );
		$this->assertStringContainsString( 'keep()', $html );
		foreach ( array( '<form', '<select', '<label', 'block()', 'widget()', 'Classic title', 'sourceURL' ) as $gone ) {
			$this->assertStringNotContainsString( $gone, $html );
		}
	}

	/**
	 * Drops the head links to the REST API, oEmbed, and XML-RPC, and keeps the ones a static site can serve.
	 */
	public function test_removes_discovery_links_without_a_warning(): void {
		$dropped = array(
			'<link rel="https://api.w.org/" href="https://example.test/blog/wp-json/">',
			'<link rel="alternate" type="application/json" href="https://example.test/blog/wp-json/wp/v2/pages/1">',
			'<link rel="alternate" type="application/json" href="https://example.test/blog/?rest_route=%2Fwp%2Fv2%2Fpages%2F1">',
			'<link rel="alternate" type="text/xml+oembed" href="https://example.test/blog/wp-json/oembed/1.0/embed?url=x&amp;format=xml">',
			'<link rel="EditURI" type="application/rsd+xml" href="https://example.test/blog/xmlrpc.php?rsd">',
			'<link rel="pingback" href="https://example.test/blog/xmlrpc.php">',
		);
		$kept    = array(
			'<link rel="canonical" href="https://example.test/blog/about/">',
			'<link rel="alternate" type="application/rss+xml" href="https://example.test/blog/feed/">',
			'<link rel="alternate" type="application/json" href="https://example.test/blog/feed.json">',
			'<link rel="alternate" type="application/json+oembed" href="https://other.example.org/oembed">',
		);
		$html    = '<html><head>' . implode( '', array_merge( $dropped, $kept ) ) . '</head><body></body></html>';

		$this->assertSame( array(), ( new ServerControlRemover() )->remove( $html, 'https://example.test/blog/' ) );

		foreach ( $dropped as $link ) {
			$this->assertStringNotContainsString( $link, $html );
		}
		foreach ( $kept as $link ) {
			$this->assertStringContainsString( $link, $html );
		}
	}

	/**
	 * Finds REST links at the address a site moved the REST API to.
	 */
	public function test_removes_discovery_links_under_a_changed_rest_prefix(): void {
		$html = '<html><head><link rel="alternate" type="application/json" href="https://example.test/api/wp/v2/pages/1"></head><body></body></html>';

		$this->assertSame( array(), ( new ServerControlRemover() )->remove( $html, 'https://example.test/', 'api' ) );
		$this->assertStringNotContainsString( '<link', $html );
	}

	/**
	 * Leaves forms that post elsewhere, and pages without any of these controls, exactly as they were.
	 */
	public function test_keeps_other_forms(): void {
		$original = '<p>Sign in <form action="https://members.example.org/wp-login.php"></form><form action="https://forms.example.org/send"></form>'
			. '<form action="https://example.test/"><input name="s"><select name="cat"></select></form></p>';
		$html     = $original;

		$this->assertSame( array(), ( new ServerControlRemover() )->remove( $html, 'https://example.test/' ) );
		$this->assertSame( $original, $html );
	}
}
