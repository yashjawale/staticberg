<?php
/**
 * Words build results for the admin screen.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Build\BuildDiagnostics;
use Staticberg\Build\RoutePlanner;
use Staticberg\Source\DocsPostType;

/**
 * Turns stored problems and error codes into translated text and edit links for the current user.
 */
final class BuildPresenter {
	/**
	 * Words grouped problems and adds edit links the current user may use.
	 *
	 * @param list<array<string, mixed>> $groups Stored groups.
	 * @return list<array<string, mixed>> Problems for the app.
	 */
	public function present_problems( array $groups ): array {
		$problems = array();
		foreach ( $groups as $group ) {
			$location = $group['location'] ?? null;
			$address  = RoutePlanner::address( (string) ( $group['routes'][0] ?? '' ) );
			$place    = null === $location ? $address : $this->place_name( $location );
			$edit_url = null === $location ? '' : $this->edit_url( $location );

			$problems[] = BuildDiagnostics::describe_problem( $group, $place ) + array(
				'category'  => $group['category'],
				'code'      => $group['code'],
				'target'    => $group['target'],
				'pages'     => array_map( RoutePlanner::address( ... ), $group['routes'] ),
				'pageCount' => $group['count'],
				'editUrl'   => $edit_url,
				'editLabel' => '' === $edit_url ? '' : $this->edit_label( (string) $location['type'] ),
				'note'      => DocsPostType::NAME === ( $location['type'] ?? '' ) ? __( 'This page comes from a Markdown file. Fix it in your repository and import again.', 'staticberg' ) : '',
			);
		}

		return $problems;
	}

	/**
	 * Names what a problem is in.
	 *
	 * @param array{type: string, title: string} $location Location from the problem locator.
	 * @return string Translated name.
	 */
	private function place_name( array $location ): string {
		$formats = array(
			/* translators: %s: template name. */
			'wp_template'      => __( 'The “%s” template', 'staticberg' ),
			/* translators: %s: template part name. */
			'wp_template_part' => __( 'The “%s” template part', 'staticberg' ),
			/* translators: %s: menu name. */
			'wp_navigation'    => __( 'The “%s” menu', 'staticberg' ),
			/* translators: %s: pattern name. */
			'wp_block'         => __( 'The “%s” pattern', 'staticberg' ),
		);

		/* translators: %s: title of a post or page. */
		return sprintf( $formats[ $location['type'] ] ?? __( '“%s”', 'staticberg' ), $location['title'] );
	}

	/**
	 * Links to the editor of a location.
	 *
	 * @param array{type: string, id: int|string} $location Location from the problem locator.
	 * @return string Admin URL, or an empty string when the user may not edit it.
	 */
	private function edit_url( array $location ): string {
		if ( in_array( $location['type'], array( 'wp_template', 'wp_template_part' ), true ) ) {
			// A template from the theme's files has no post to link to, so build core's editor link from its ID.
			return current_user_can( 'edit_theme_options' )
				? admin_url( sprintf( get_post_type_object( $location['type'] )->_edit_link, $location['type'], rawurlencode( (string) $location['id'] ) ) )
				: '';
		}

		return (string) get_edit_post_link( (int) $location['id'], 'raw' );
	}

	/**
	 * Labels an edit link.
	 *
	 * @param string $type Location type.
	 * @return string Translated label.
	 */
	private function edit_label( string $type ): string {
		return match ( $type ) {
			'wp_template'      => __( 'Edit template', 'staticberg' ),
			'wp_template_part' => __( 'Edit template part', 'staticberg' ),
			'wp_navigation'    => __( 'Edit menu', 'staticberg' ),
			'wp_block'         => __( 'Edit pattern', 'staticberg' ),
			default            => __( 'Edit content', 'staticberg' ),
		};
	}

	/**
	 * Words why a build did not start or did not finish.
	 *
	 * @param string $code Stable error code.
	 * @return string Translated message.
	 */
	public function error_message( string $code ): string {
		$messages = array(
			'invalid_destination_url'    => __( 'Enter an HTTP or HTTPS address without spaces, a user name, a password, "?", or "#".', 'staticberg' ),
			'build_running'              => __( 'A build is already running. Wait for it to finish, or cancel it.', 'staticberg' ),
			'temporary_directory'        => __( 'A private build location could not be created. Check that the uploads folder is writable.', 'staticberg' ),
			'invalid_output_path'        => __( 'A private build location could not be created. Check that the uploads folder is writable.', 'staticberg' ),
			'problems'                   => __( 'The build has problems, so it cannot be downloaded.', 'staticberg' ),
			'abandoned'                  => __( 'The build made no progress for a day and was removed. Build again.', 'staticberg' ),
			'step_failed'                => __( 'The same step of the build failed three times, probably because the server ran out of time or memory. Check the server’s error log.', 'staticberg' ),
			'state_lost'                 => __( 'The files of the build disappeared. Build again.', 'staticberg' ),
			'output_io_failed'           => __( 'The build could not write its files. Check the free disk space and the uploads folder.', 'staticberg' ),
			'search_indexer_unavailable' => __( 'Search is on, but Pagefind, the program that indexes the site, cannot be run on this server. Install it, turn search off under Settings, or build with GitHub Actions.', 'staticberg' ),
			'search_index_failed'        => __( 'The search index could not be created. Check the server’s error log, or turn search off under Settings.', 'staticberg' ),
			'search_route_collision'     => __( 'A page uses an address that search needs (/search/, /pagefind/, or /staticberg-search/). Change that page’s address, or turn search off.', 'staticberg' ),
			'zip_failed'                 => __( 'The ZIP file could not be created. Check the free disk space.', 'staticberg' ),
			'route_collision'            => __( 'Two pages would be written to the same file. Change one page’s address.', 'staticberg' ),
			'protected_front_page'       => __( 'The front page is password protected, so the site has no home page to publish. Remove its password, or choose another front page.', 'staticberg' ),
		);

		return $messages[ $code ] ?? __( 'The build could not be completed. Check that the site’s pages load, then build again.', 'staticberg' );
	}
}
