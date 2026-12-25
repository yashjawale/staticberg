<?php
/**
 * Lets a test act between SourceFilesystem's deletions, as another process could.
 *
 * PHP resolves an unqualified function call in the caller's namespace first, so this `unlink()` stands in for
 * PHP's own inside `Staticberg\Source`. It only passes through unless a test sets the callback.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Source;

/**
 * Deletes a file, then tells a waiting test which one.
 *
 * @param string $filename File to delete.
 * @return bool Whether it was deleted.
 */
function unlink( string $filename ): bool { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Must have PHP's own name to stand in for it.
	$removed = \unlink( $filename ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- WordPress is not loaded in unit tests.
	if ( isset( $GLOBALS['staticberg_test_after_unlink'] ) ) {
		$GLOBALS['staticberg_test_after_unlink']( $filename );
	}

	return $removed;
}
