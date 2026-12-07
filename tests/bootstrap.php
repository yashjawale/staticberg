<?php
/**
 * PHPUnit bootstrap for tests that run without WordPress.
 *
 * @package Staticberg\Tests
 */

if ( ! function_exists( '__' ) ) {
	/**
	 * Returns the text untranslated, standing in for WordPress's translation function.
	 *
	 * @param string $text Text to translate.
	 * @return string The same text.
	 */
	function __( string $text ): string { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Stubs core's __() so pure classes can be unit tested without loading WordPress.
		return $text;
	}
}

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
