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
	 * Leaves forms that post elsewhere, and pages without any of these controls, exactly as they were.
	 */
	public function test_keeps_other_forms(): void {
		$original = '<p>Sign in <form action="https://members.example.org/wp-login.php"></form><form action="https://forms.example.org/send"></form></p>';
		$html     = $original;

		$this->assertSame( array(), ( new ServerControlRemover() )->remove( $html, 'https://example.test/' ) );
		$this->assertSame( $original, $html );
	}
}
