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
			/* translators: 1: output path, 2: link. */
			'unsupported_internal_route_link'    => __( '%1$s links to %2$s, a route type that is not supported.', 'staticberg' ),
			/* translators: 1: output path, 2: link. */
			'unsupported_rest_link'              => __( '%1$s links to %2$s, a REST API or oEmbed endpoint, which the static site does not have.', 'staticberg' ),
			/* translators: 1: output path, 2: link. */
			'unsupported_admin_link'             => __( '%1$s links to %2$s in the WordPress admin, which the static site does not have.', 'staticberg' ),
			/* translators: %s: output path. */
			'unsupported_search_link'            => __( '%s links to search, which is not supported.', 'staticberg' ),
			/* translators: 1: output path, 2: link. */
			'unsupported_preview_link'           => __( '%1$s links to %2$s, a preview, which is not supported.', 'staticberg' ),
			/* translators: 1: output path, 2: link. */
			'unsupported_author_archive_link'    => __( '%1$s links to %2$s, an author archive, which is not supported.', 'staticberg' ),
			/* translators: 1: output path, 2: link. */
			'unsupported_date_archive_link'      => __( '%1$s links to %2$s, a date archive, which is not supported.', 'staticberg' ),
			/* translators: 1: output path, 2: link. */
			'unsupported_taxonomy_archive_link'  => __( '%1$s links to %2$s, a custom taxonomy archive, which is not supported.', 'staticberg' ),
			/* translators: 1: output path, 2: link. */
			'unsupported_post_type_link'         => __( '%1$s links to %2$s, a custom post type, which is not supported.', 'staticberg' ),
			/* translators: %s: output path. */
			'author_archive_link_removed'        => __( 'Author links in %s were replaced by the author names, because author pages are not exported.', 'staticberg' ),
			/* translators: %s: output path. */
			'comment_form_removed'               => __( 'The comment form in %s was removed, because a static site cannot receive comments.', 'staticberg' ),
			/* translators: %s: output path. */
			'login_form_removed'                 => __( 'The login form in %s was removed, because visitors cannot sign in to a static site.', 'staticberg' ),
			/* translators: %s: output path. */
			'archive_dropdown_removed'           => __( 'The archives dropdown in %s was removed, because date archives are not exported.', 'staticberg' ),
			/* translators: %s: output path. */
			'category_dropdown_removed'          => __( 'The categories dropdown in %s was removed, because it needs WordPress to open the chosen page.', 'staticberg' ),
			/* translators: %s: output path. */
			'date_archive_link_removed'          => __( 'Date archive links in %s were replaced by their text, because date archives are not exported.', 'staticberg' ),
			/* translators: %s: output path. */
			'admin_link_removed'                 => __( 'Links to the WordPress admin in %s were replaced by their text.', 'staticberg' ),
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

	/**
	 * Words one grouped problem for the dashboard.
	 *
	 * @param array{category: string, code: string, target: string, status: int, count: int, routes: list<string>} $group Problem from {@see BuildResults::group()}.
	 * @param string                                                                                               $place What the problem is in, such as a template part's name or a page's address.
	 * @return array{title: string, detail: string} Translated, plain-text wording.
	 */
	public static function describe_problem( array $group, string $place ): array {
		$target = $group['target'];
		$status = $group['status'];
		switch ( $group['code'] ) {
			case 'broken_link':
				/* translators: %s: page or template part. */
				$title = __( '%s links to a missing page', 'staticberg' );
				/* translators: %s: address of the link. */
				$detail = sprintf( __( '%s is not part of the static site. Publish that page, or change the link.', 'staticberg' ), $target );
				break;
			case 'outside_base_path':
				/* translators: %s: page or template part. */
				$title = __( '%s links outside the published site', 'staticberg' );
				/* translators: %s: address of the link. */
				$detail = sprintf( __( '%s does not start with the address the site is published under.', 'staticberg' ), $target );
				break;
			case 'missing_asset':
			case 'asset_request_failed':
				/* translators: %s: page or template part. */
				$title = __( '%s uses a file that could not be found', 'staticberg' );
				/* translators: %s: file name. */
				$detail = sprintf( __( '%s could not be downloaded. Choose another file, or remove the block that uses it.', 'staticberg' ), wp_basename( $target ) );
				break;
			case 'asset_too_large':
				/* translators: %s: page or template part. */
				$title = __( '%s uses a file that is too large', 'staticberg' );
				/* translators: %s: file name. */
				$detail = sprintf( __( '%s is larger than 100 MB. Use a smaller file.', 'staticberg' ), wp_basename( $target ) );
				break;
			case 'unsafe_asset_path':
				/* translators: %s: page or template part. */
				$title = __( '%s uses a file at an unsafe address', 'staticberg' );
				/* translators: %s: address of the file. */
				$detail = sprintf( __( 'Correct the address %s.', 'staticberg' ), $target );
				break;
			case 'authoring_url_present':
				/* translators: %s: page or template part. */
				$title = __( '%s still contains this WordPress site’s address', 'staticberg' );
				/* translators: %s: address. */
				$detail = sprintf( __( '%s would not work on the published site. Remove it or write it as a link.', 'staticberg' ), $target );
				break;
			case 'unexpected_status':
				/* translators: %s: page address. */
				$title = __( '%s could not be built', 'staticberg' );
				/* translators: %d: HTTP status code. */
				$detail = sprintf( __( 'It returned HTTP status %d. Check that it loads without signing in or redirecting.', 'staticberg' ), $status );
				break;
			case 'render_request_failed':
				/* translators: %s: page address. */
				$title  = __( '%s could not be built', 'staticberg' );
				$detail = __( 'The site did not answer the request for it. Check that the page loads.', 'staticberg' );
				break;
			case 'response_too_large':
				/* translators: %s: page address. */
				$title  = __( '%s is too large', 'staticberg' );
				$detail = __( 'A page may be at most 10 MB.', 'staticberg' );
				break;
			case 'unsupported_content_type':
			case 'empty_response':
			case 'invalid_html':
			case 'invalid_xml':
				/* translators: %s: page address. */
				$title  = __( '%s could not be built', 'staticberg' );
				$detail = __( 'It did not return a readable page. Check that it loads.', 'staticberg' );
				break;
			case 'missing_page':
				/* translators: %s: file name. */
				$title  = __( '%s is missing', 'staticberg' );
				$detail = __( 'A static site needs this page.', 'staticberg' );
				break;
			case 'unsupported_search_link':
				/* translators: %s: page or template part. */
				$title  = __( '%s has a search box', 'staticberg' );
				$detail = __( 'Visitors will see it, but it will not find anything. To make search work, use the Search block and turn on search under Settings.', 'staticberg' );
				break;
			case 'comment_form_removed':
				/* translators: %s: page or template part. */
				$title  = __( '%s had a comment form, which was removed', 'staticberg' );
				$detail = __( 'Visitors cannot comment on a static site. Existing comments are still shown.', 'staticberg' );
				break;
			case 'login_form_removed':
				/* translators: %s: page or template part. */
				$title  = __( '%s had a login form, which was removed', 'staticberg' );
				$detail = __( 'Visitors cannot sign in to a static site.', 'staticberg' );
				break;
			case 'archive_dropdown_removed':
				/* translators: %s: page or template part. */
				$title  = __( '%s had an archives dropdown, which was removed', 'staticberg' );
				$detail = __( 'Archives by day, month, or year are not part of a static site.', 'staticberg' );
				break;
			case 'category_dropdown_removed':
				/* translators: %s: page or template part. */
				$title  = __( '%s had a categories dropdown, which was removed', 'staticberg' );
				$detail = __( 'The dropdown needs WordPress. A list of categories with links works on a static site.', 'staticberg' );
				break;
			case 'unsupported_independent_pagination':
				/* translators: %s: page or template part. */
				$title  = __( '%s has a list of posts with its own page numbers', 'staticberg' );
				$detail = __( 'Only the first page of that list is exported.', 'staticberg' );
				break;
			case 'unsupported_multipage_content':
				/* translators: %s: page or post. */
				$title  = __( '%s is split into several pages', 'staticberg' );
				$detail = __( 'Only its first page is exported. Remove the page breaks to publish all of it.', 'staticberg' );
				break;
			case 'unavailable_script_asset':
				/* translators: %s: page address. */
				$title = __( 'A script or style on %s names a missing file', 'staticberg' );
				/* translators: %s: address of the file. */
				$detail = sprintf( __( '%s could not be copied. Something on the page may not work.', 'staticberg' ), $target );
				break;
			case 'author_archive_link_removed':
				return array(
					'title'  => __( 'Author names are shown as plain text', 'staticberg' ),
					'detail' => __( 'Author pages are not part of a static site.', 'staticberg' ),
				);
			case 'date_archive_link_removed':
				return array(
					'title'  => __( 'Links to date archives are shown as plain text', 'staticberg' ),
					'detail' => __( 'Archives by day, month, or year are not part of a static site.', 'staticberg' ),
				);
			case 'admin_link_removed':
				return array(
					'title'  => __( 'Links to the WordPress dashboard are shown as plain text', 'staticberg' ),
					'detail' => __( 'Visitors cannot sign in to a static site.', 'staticberg' ),
				);
			case 'unexported_internal_route_link':
				return array(
					'title'  => __( 'Links to unpublished content were removed', 'staticberg' ),
					'detail' => __( 'Their text stays on the page.', 'staticberg' ),
				);
			case 'unsupported_feed_entries_filtered':
				return array(
					'title'  => __( 'Some entries were left out of feeds', 'staticberg' ),
					'detail' => __( 'They point at content that is not exported.', 'staticberg' ),
				);
			case 'unsupported_sitemap_urls_filtered':
				return array(
					'title'  => __( 'Some addresses were left out of the sitemap', 'staticberg' ),
					'detail' => __( 'They point at content that is not exported.', 'staticberg' ),
				);
			default:
				/* translators: %s: page or template part. */
				$title = __( '%s has a link that will not work', 'staticberg' );
				/* translators: %s: address of the link. */
				$with_target = __( '%s points to a part of WordPress that a static site does not have.', 'staticberg' );
				$detail      = '' === $target ? __( 'It points to a part of WordPress that a static site does not have.', 'staticberg' ) : sprintf( $with_target, $target );
		}

		return array(
			'title'  => sprintf( $title, $place ),
			'detail' => $detail,
		);
	}

	/**
	 * Words one change made to the site since the last build.
	 *
	 * @param array{change: string, kind: string, title: string} $change Change from {@see SiteChanges::between()}.
	 * @return array{title: string, detail: string} What changed and how.
	 */
	public static function describe_change( array $change ): array {
		$title = $change['title'];
		switch ( $change['kind'] ) {
			case 'styles':
				return array(
					'title'  => __( 'Site styles', 'staticberg' ),
					'detail' => __( 'Affects every page', 'staticberg' ),
				);
			case 'theme':
				return array(
					'title'  => $title,
					'detail' => __( 'Theme changed or updated', 'staticberg' ),
				);
			case 'settings':
				return array(
					'title'  => __( 'Site settings', 'staticberg' ),
					'detail' => __( 'Changed', 'staticberg' ),
				);
			case 'plugins':
				return array(
					'title'  => __( 'Plugins', 'staticberg' ),
					'detail' => __( 'Activated, deactivated, or updated', 'staticberg' ),
				);
			case 'address':
				return array(
					'title'  => __( 'Website address', 'staticberg' ),
					'detail' => __( 'Changed in settings', 'staticberg' ),
				);
		}

		$details = array(
			'post'             => array( __( 'New post', 'staticberg' ), __( 'Post updated', 'staticberg' ), __( 'Post removed', 'staticberg' ) ),
			'page'             => array( __( 'New page', 'staticberg' ), __( 'Page updated', 'staticberg' ), __( 'Page removed', 'staticberg' ) ),
			'staticberg_doc'   => array( __( 'New document', 'staticberg' ), __( 'Document updated', 'staticberg' ), __( 'Document removed', 'staticberg' ) ),
			'wp_navigation'    => array( __( 'New menu', 'staticberg' ), __( 'Menu updated', 'staticberg' ), __( 'Menu removed', 'staticberg' ) ),
			'wp_block'         => array( __( 'New pattern', 'staticberg' ), __( 'Pattern updated', 'staticberg' ), __( 'Pattern removed', 'staticberg' ) ),
			'wp_template'      => array( __( 'New template', 'staticberg' ), __( 'Template updated', 'staticberg' ), __( 'Template removed', 'staticberg' ) ),
			'wp_template_part' => array( __( 'New template part', 'staticberg' ), __( 'Template part updated', 'staticberg' ), __( 'Template part removed', 'staticberg' ) ),
			'category'         => array( __( 'New category', 'staticberg' ), __( 'Category updated', 'staticberg' ), __( 'Category removed', 'staticberg' ) ),
			'post_tag'         => array( __( 'New tag', 'staticberg' ), __( 'Tag updated', 'staticberg' ), __( 'Tag removed', 'staticberg' ) ),
		);
		$index   = array(
			'added'   => 0,
			'edited'  => 1,
			'removed' => 2,
		);

		return array(
			'title'  => '' === $title ? __( '(no title)', 'staticberg' ) : $title,
			'detail' => $details[ $change['kind'] ][ $index[ $change['change'] ] ] ?? __( 'Changed', 'staticberg' ),
		);
	}
}
