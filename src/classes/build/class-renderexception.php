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
	 * Creates a build failure.
	 *
	 * @param string          $error_code Stable machine-readable code.
	 * @param string          $message    Plain-text diagnostic for logs and the CLI.
	 * @param \Throwable|null $previous   Underlying cause, kept for diagnostics.
	 */
	public function __construct( string $error_code, string $message, ?\Throwable $previous = null ) {
		parent::__construct( $message, 0, $previous );
		$this->error_code = $error_code;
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
