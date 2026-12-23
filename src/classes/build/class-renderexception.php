<?php
/**
 * Build failure with a stable machine-readable code.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Describes why rendering, collecting, rewriting, writing, or packaging a static build failed.
 */
final class RenderException extends \RuntimeException {
	/**
	 * Stable code that callers branch on, such as `unexpected_status`; independent of the message text.
	 *
	 * @var string
	 */
	private string $error_code;

	/**
	 * Route and HTTP status of a page that failed to render; null for other failures.
	 *
	 * @var array{route: string, status: int}|null
	 */
	private ?array $failed_route;

	/**
	 * Creates a build failure.
	 *
	 * @param string                                 $error_code Stable machine-readable code.
	 * @param string                                 $message    Plain-text diagnostic for logs and the CLI.
	 * @param \Throwable|null                        $previous   Underlying cause, kept for diagnostics.
	 * @param array{route: string, status: int}|null $failed_route Page that failed to render; status 0 means no response.
	 */
	public function __construct( string $error_code, string $message, ?\Throwable $previous = null, ?array $failed_route = null ) {
		parent::__construct( $message, 0, $previous );
		$this->error_code   = $error_code;
		$this->failed_route = $failed_route;
	}

	/**
	 * Gets the page that failed to render, which is safe to show to someone who may run a build.
	 *
	 * @return array{route: string, status: int}|null
	 */
	public function get_failed_route(): ?array {
		return $this->failed_route;
	}

	/**
	 * Gets the stable error code for this failure.
	 *
	 * @return string
	 */
	public function get_error_code(): string {
		return $this->error_code;
	}
}
