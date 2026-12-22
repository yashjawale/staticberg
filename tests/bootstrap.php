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

if ( ! function_exists( 'get_comment_delimited_block_content' ) ) {
	/**
	 * Writes block comments as WordPress does, for names and attributes that need no escaping.
	 *
	 * @param string               $name       Block name.
	 * @param array<string, mixed> $attributes Block attributes.
	 * @param string               $content    Block content.
	 * @return string Block markup.
	 */
	function get_comment_delimited_block_content( string $name, array $attributes, string $content ): string { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Stubs core's function so the Markdown renderer can be unit tested without loading WordPress.
		$name       = str_replace( 'core/', '', $name );
		$attributes = array() === $attributes ? '' : json_encode( $attributes ) . ' '; // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- WordPress is not loaded in unit tests.

		return "<!-- wp:{$name} {$attributes}-->{$content}<!-- /wp:{$name} -->";
	}
}

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
