<?php
/**
 * Turns stable build and validation codes into messages and CI log lines.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Presents diagnostics without changing them: codes stay the contract, and only the wording is translated.
 */
final class BuildDiagnostics {
	/**
	 * Describes a validation finding.
	 *
	 * @param array{code: string, path: string, target: string} $finding Finding from {@see OutputValidator}.
	 * @return string Translated, actionable message that names the file.
	 */
	public static function describe_finding( array $finding ): string {
		$messages = array(
			/* translators: %1$s: output file. */
			'missing_page'          => __( 'The build did not produce the required file %1$s.', 'staticberg' ),
			/* translators: %1$s: output file. */
			'invalid_html'          => __( '%1$s could not be read as HTML.', 'staticberg' ),
			/* translators: %1$s: output file. */
			'invalid_xml'           => __( '%1$s is not well-formed XML.', 'staticberg' ),
			/* translators: 1: output file, 2: link. */
			'broken_link'           => __( '%1$s links to %2$s, which is not in the exported site.', 'staticberg' ),
			/* translators: 1: output file, 2: asset URL. */
			'missing_asset'         => __( '%1$s refers to %2$s, which is not in the exported site.', 'staticberg' ),
			/* translators: 1: output file, 2: link. */
			'outside_base_path'     => __( '%1$s links to %2$s, which points outside the project path the site is published under.', 'staticberg' ),
			/* translators: 1: output file, 2: authoring site URL. */
			'authoring_url_present' => __( '%1$s still contains the authoring site URL %2$s.', 'staticberg' ),
		);

		/* translators: 1: output file, 2: offending value, 3: finding code. */
		$fallback = __( '%1$s failed validation (%3$s).', 'staticberg' );
		$message  = $messages[ $finding['code'] ] ?? $fallback;

		return sprintf( $message, $finding['path'], $finding['target'], $finding['code'] );
	}

	/**
	 * Describes a build warning from the manifest.
	 *
	 * @param array{code: string, route: string, target?: string} $warning Warning from {@see BuildService::build()}.
	 * @return string Translated message that names the route.
	 */
	public static function describe_warning( array $warning ): string {
		$messages = array(
			/* translators: %s: output path. */
			'optional_route_not_found'           => __( 'The optional route %s does not exist on this site and was skipped.', 'staticberg' ),
			/* translators: %s: output path. */
			'unsupported_feed_entries_filtered'  => __( 'Feed entries that are not exported were removed from %s.', 'staticberg' ),
			/* translators: %s: output path. */
			'unsupported_sitemap_urls_filtered'  => __( 'Sitemap URLs that are not exported were removed from %s.', 'staticberg' ),
			/* translators: %s: output path. */
			'unsupported_independent_pagination' => __( '%s has a Query Loop with its own pagination, which is not supported.', 'staticberg' ),
			/* translators: %s: output path. */
			'unsupported_multipage_content'      => __( '%s has multipage content, which is not supported.', 'staticberg' ),
			/* translators: %s: output path. */
			'unexported_internal_route_link'     => __( '%s links to content that is not exported.', 'staticberg' ),
			/* translators: %s: output path. */
			'unsupported_internal_route_link'    => __( '%s links to a route type that is not supported.', 'staticberg' ),
			/* translators: %s: output path. */
			'unsupported_rest_link'              => __( '%s links to a REST API or oEmbed endpoint, which the static site does not have.', 'staticberg' ),
			/* translators: %s: output path. */
			'unsupported_admin_link'             => __( '%s links to the WordPress admin, which the static site does not have.', 'staticberg' ),
			/* translators: %s: output path. */
			'unsupported_search_link'            => __( '%s links to search, which is not supported.', 'staticberg' ),
			/* translators: %s: output path. */
			'unsupported_preview_link'           => __( '%s links to a preview, which is not supported.', 'staticberg' ),
			/* translators: %s: output path. */
			'unsupported_author_archive_link'    => __( '%s links to an author archive, which is not supported.', 'staticberg' ),
			/* translators: %s: output path. */
			'unsupported_date_archive_link'      => __( '%s links to a date archive, which is not supported.', 'staticberg' ),
			/* translators: %s: output path. */
			'unsupported_taxonomy_archive_link'  => __( '%s links to a custom taxonomy archive, which is not supported.', 'staticberg' ),
			/* translators: %s: output path. */
			'unsupported_post_type_link'         => __( '%s links to a custom post type, which is not supported.', 'staticberg' ),
			/* translators: 1: output path, 2: path of the missing file. */
			'unavailable_script_asset'           => __( 'A script or style in %1$s names %2$s, which could not be copied.', 'staticberg' ),
		);

		// Link diagnostics share one shape; an unlisted code still names its route and code so nothing is hidden.
		/* translators: %s: output path. */
		$fallback = __( '%s has an unsupported feature (see the code in the manifest).', 'staticberg' );
		$message  = $messages[ $warning['code'] ] ?? $fallback;

		return sprintf( $message, $warning['route'], $warning['target'] ?? '' ) . ' [' . $warning['code'] . ']';
	}

	/**
	 * Formats a GitHub Actions workflow command, which the runner shows as an annotation on the run.
	 *
	 * @param string $level   `error`, `warning`, or `notice`.
	 * @param string $message Message text.
	 * @param string $file    Optional file the annotation refers to.
	 * @return string One log line.
	 */
	public static function annotation( string $level, string $message, string $file = '' ): string {
		// Values in a workflow command are percent-encoded so a newline or a colon cannot end or forge a command.
		$escape_data     = static fn( string $value ): string => str_replace( array( '%', "\r", "\n" ), array( '%25', '%0D', '%0A' ), $value );
		$escape_property = static fn( string $value ): string => str_replace( array( ':', ',' ), array( '%3A', '%2C' ), $escape_data( $value ) );
		$properties      = '' === $file ? '' : ' file=' . $escape_property( $file );

		return '::' . $level . $properties . '::' . $escape_data( $message );
	}
}
