<?php
/**
 * REST endpoint that highlights code for the block editor.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Traits\RestEndpoints;
use Staticberg\Traits\Singleton;

/**
 * Highlights with the same service as published pages, so the editor's colors match them.
 */
final class HighlightRestApi {
	use Singleton;
	use RestEndpoints;

	/**
	 * Longest code the editor can have highlighted, in characters.
	 *
	 * @var int
	 */
	private const MAX_LENGTH = 100000;

	/**
	 * Registers the highlight endpoint.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/highlight',
			array(
				// The code travels in the body, as it is too long for an address.
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'highlight' ),
				'permission_callback' => array( $this, 'can_edit' ),
				'args'                => array(
					'code'     => self::REQUIRED_STRING + array( 'maxLength' => self::MAX_LENGTH ),
					'language' => self::REQUIRED_STRING,
				),
			)
		);
	}

	/**
	 * Tells whether the current user writes content.
	 *
	 * @return bool True for users who can edit posts.
	 */
	public function can_edit(): bool {
		return current_user_can( 'edit_posts' );
	}

	/**
	 * Highlights code. Nothing is stored.
	 *
	 * @param \WP_REST_Request $request Request with `code` as written, and `language`.
	 * @return \WP_REST_Response The highlighted HTML, or null when the published block would stay plain.
	 */
	public function highlight( \WP_REST_Request $request ): \WP_REST_Response {
		// The highlighter takes the escaped contents of an element; entities written in the code are kept.
		$inner = htmlspecialchars( $request['code'], ENT_QUOTES | ENT_HTML5 );

		return $this->respond_with( array( 'html' => CodeHighlighter::highlight( $inner, strtolower( $request['language'] ) ) ) );
	}
}
