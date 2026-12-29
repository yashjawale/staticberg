<?php
/**
 * Portable source failure with a stable machine-readable code.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Describes why a source snapshot could not be read, validated, exported, or imported.
 *
 * Messages are plain text for CLI output and always lead with the affected source path when one
 * applies; screens use {@see self::get_screen_message()} instead. Anything that renders them as
 * HTML must escape them. Error codes are stable and independent of the translated message:
 *
 * - `invalid_path`: a path cannot be a safe, portable filename.
 * - `path_collision`: two entities map to the same source path.
 * - `invalid_file`: a source file is malformed or breaks the format's rules.
 * - `unsupported_file`: the source contains a file this format version does not define.
 * - `unsupported_feature`: site content or a site entity cannot be represented in source yet.
 * - `missing_reference`: a reference points at an entity or file that does not exist.
 * - `invalid_archive`: a ZIP is unsafe or exceeds the extraction limits.
 * - `io_error`: a filesystem operation failed.
 * - `forbidden`: the current user may not import.
 * - `site_not_empty`: import was requested for a site that already has content.
 * - `partial_import`: an earlier import stopped partway, and the site has not been reset.
 * - `sample_content_present`: import needs confirmation to remove WordPress's default sample content.
 * - `import_failed`: WordPress rejected a record while importing.
 * - `theme_required`: the source has no theme declaration, or Git options were given without a theme source.
 * - `theme_mismatch`: the active theme is not the declared one.
 * - `theme_conflict`: a different theme is already installed where the declared one belongs.
 * - `theme_install_failed`: the declared theme could not be downloaded, installed, or activated.
 * - `plugin_mismatch`: a declared plugin is not installed and active as declared.
 * - `plugin_conflict`: a different plugin is already installed where a declared one belongs.
 * - `plugin_install_failed`: a declared plugin could not be downloaded, installed, or activated.
 * - `release_not_found`: the GitHub repository or release does not exist.
 * - `release_asset`: the release has no ZIP file, or several and none was named.
 * - `release_changed`: a release's ZIP file is no longer the one that was confirmed.
 * - `github_unreachable`: GitHub could not be asked about releases.
 * - `no_theme_update`: the active theme has no newer tag to update to.
 * - `no_plugin_update`: the plugin has no newer tag to update to.
 * - `confirmation_required`: installing theme or plugin code needs the user's confirmation.
 * - `destination_required`: no address says where the site is published, so a source or a build has nothing to use.
 * - `invalid_destination`: an address given directly, as an override, cannot be a site's public URL.
 */
final class SourceException extends \RuntimeException {
	/**
	 * Stable machine-readable code.
	 *
	 * @var string
	 */
	private string $error_code;

	/**
	 * Source path the failure refers to, or an empty string.
	 *
	 * @var string
	 */
	private string $source_path;

	/**
	 * Message without the path.
	 *
	 * @var string
	 */
	private string $explanation;

	/**
	 * Creates a failure. Use {@see self::create()}.
	 *
	 * @param string          $error_code  Stable machine-readable code.
	 * @param string          $message     Plain-text explanation.
	 * @param string          $source_path Affected source path, or an empty string.
	 * @param \Throwable|null $previous    Underlying failure, if any.
	 */
	private function __construct( string $error_code, string $message, string $source_path, ?\Throwable $previous ) {
		parent::__construct( '' === $source_path ? $message : $source_path . ': ' . $message, 0, $previous );
		$this->error_code  = $error_code;
		$this->source_path = $source_path;
		$this->explanation = $message;
	}

	/**
	 * Builds a failure with a code and the path it refers to.
	 *
	 * A named constructor keeps throw sites short and keeps codes in one reviewable vocabulary.
	 *
	 * @param string          $error_code  Stable machine-readable code.
	 * @param string          $message     Plain-text, already translated explanation.
	 * @param string          $source_path Affected source path, or an empty string.
	 * @param \Throwable|null $previous    Underlying failure, if any.
	 * @return self
	 */
	public static function create( string $error_code, string $message, string $source_path = '', ?\Throwable $previous = null ): self {
		return new self( $error_code, $message, $source_path, $previous );
	}

	/**
	 * Builds an `import_failed` failure from a `WP_Error` returned by a WordPress API.
	 *
	 * @param \WP_Error $error       Error returned by WordPress.
	 * @param string    $source_path Source path of the record being imported.
	 * @return self
	 */
	public static function from_wp_error( \WP_Error $error, string $source_path ): self {
		return new self( 'import_failed', $error->get_error_message(), $source_path, null );
	}

	/**
	 * Gets the stable machine-readable error code.
	 *
	 * @return string
	 */
	public function get_error_code(): string {
		return $this->error_code;
	}

	/**
	 * Gets the affected source path.
	 *
	 * @return string Relative source path, or an empty string when none applies.
	 */
	public function get_source_path(): string {
		return $this->source_path;
	}

	/**
	 * Gets the message without the path in front.
	 *
	 * @return string Plain-text explanation.
	 */
	public function get_explanation(): string {
		return $this->explanation;
	}

	/**
	 * Words the failure for a screen, which must not show where things are on the server.
	 *
	 * @return string The message, without its path when that is a location on the server.
	 */
	public function get_screen_message(): string {
		// Source paths are relative and URLs are public. Anything absolute is on the server, such as the private uploads folder.
		return 1 === preg_match( '#^(?:/|\\\\|(?!https?:)[A-Za-z][A-Za-z0-9+.-]*:[\\\\/])#', $this->source_path ) ? $this->explanation : $this->getMessage();
	}
}
