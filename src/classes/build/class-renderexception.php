<?php
/**
 * Renderer failure with a stable machine-readable code.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Represents a homepage rendering failure.
 */
final class RenderException extends \RuntimeException {
	/**
	 * Gets the stable error code for this failure.
	 *
	 * @return string
	 */
	public function get_error_code(): string {
		return (string) $this->getCode();
	}
}
