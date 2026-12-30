<?php
/**
 * Decides whether a site may be imported into.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Enforces the "import only into an empty site" rule and removes WordPress's untouched sample content.
 */
final class ImportGuard {
	/**
	 * Posts WordPress creates on installation, as post type and slug.
	 *
	 * @var array<int, array{0: string, 1: string}>
	 */
	private const SAMPLE_CONTENT = array(
		array( 'post', 'hello-world' ),
		array( 'page', 'sample-page' ),
		array( 'page', 'privacy-policy' ),
	);

	/**
	 * Checks permission and emptiness without changing anything.
	 *
	 * @return bool Whether importing would delete WordPress's default sample content, which needs confirmation.
	 * @throws SourceException With code `forbidden` or `site_not_empty`.
	 */
	public function has_sample_content(): bool {
		return array() !== $this->inspect()['samples'];
	}

	/**
	 * Checks everything {@see self::prepare()} requires, without changing anything.
	 *
	 * @param bool $remove_sample_content Whether the user confirmed deleting WordPress's default sample content.
	 * @return array{samples: int[], automatic: \WP_Post[]} What preparing the site would delete.
	 * @throws SourceException With code `forbidden`, `site_not_empty`, or `sample_content_present`.
	 */
	public function assert_allowed( bool $remove_sample_content ): array {
		$found = $this->inspect();
		if ( array() !== $found['samples'] && ! $remove_sample_content ) {
			throw SourceException::create( 'sample_content_present', __( "The site still has WordPress's default sample content (Hello world!, Sample Page, Privacy Policy), which import deletes.", 'staticberg' ) );
		}

		return $found;
	}

	/**
	 * Checks permission and emptiness, then removes the sample content.
	 *
	 * Nothing is changed unless every check passes.
	 *
	 * @param bool $remove_sample_content Whether the user confirmed deleting WordPress's default sample content.
	 * @throws SourceException With code `forbidden`, `site_not_empty`, or `sample_content_present`.
	 */
	public function prepare( bool $remove_sample_content ): void {
		$found = $this->assert_allowed( $remove_sample_content );

		foreach ( $found['samples'] as $post_id ) {
			wp_delete_post( $post_id, true );
		}
		foreach ( $found['automatic'] as $post ) {
			// Source may define a menu with the same slug, which WordPress would otherwise rename. Global styles are kept: import fills that record.
			if ( 'wp_navigation' === $post->post_type ) {
				wp_delete_post( $post->ID, true );
			}
		}
	}

	/**
	 * Checks that a file can be added below an uploads folder without replacing anything, before the site changes.
	 *
	 * @param string $base        Absolute uploads or fonts folder.
	 * @param string $relative    Path below it.
	 * @param string $source_path Source file, named in diagnostics.
	 * @throws SourceException With code `site_not_empty` when the file exists, or `io_error` when it cannot be written.
	 */
	public static function assert_can_add_file( string $base, string $relative, string $source_path ): void {
		$target = $base . '/' . $relative;
		// An existing upload means the site was not empty, for example after a failed import whose files were not cleared.
		if ( file_exists( $target ) ) {
			throw SourceException::create( 'site_not_empty', __( 'A file already exists at this upload path. Reset the site, including its uploads folder, and import again.', 'staticberg' ), $source_path );
		}
		$blocked = SourceFilesystem::blocked_directory( $target );
		if ( null === $blocked ) {
			return;
		}

		// Named from the uploads folder down, so the message does not show where the site is on the server.
		$folder = str_starts_with( $blocked . '/', $base . '/' ) ? basename( $base ) . substr( $blocked, strlen( $base ) ) : basename( $blocked );

		throw SourceException::create(
			'io_error',
			/* translators: %s: folder such as "uploads/2026/10". */
			sprintf( __( 'WordPress cannot write to the folder "%s". Fix its permissions and try again.', 'staticberg' ), $folder ),
			$source_path
		);
	}

	/**
	 * Copies one source file into place, naming the source file rather than the server path when it fails.
	 *
	 * @param string $from        Existing file.
	 * @param string $to          New file.
	 * @param string $source_path Source file, named in diagnostics.
	 * @throws SourceException With code `io_error`.
	 */
	public static function copy_file( string $from, string $to, string $source_path ): void {
		try {
			SourceFilesystem::copy_file( $from, $to );
		} catch ( SourceException $exception ) {
			throw SourceException::create( $exception->get_error_code(), $exception->get_explanation(), $source_path, $exception );
		}
	}

	/**
	 * Sorts the site's content into what import may delete and what rules it out.
	 *
	 * @return array{samples: int[], automatic: \WP_Post[]} Untouched sample posts, and records WordPress made by itself.
	 * @throws SourceException With code `forbidden` or `site_not_empty`.
	 */
	private function inspect(): array {
		// Importing as a user who may not post unfiltered HTML would let WordPress's KSES filters rewrite block markup.
		if ( ! current_user_can( 'import' ) || ! current_user_can( 'unfiltered_html' ) ) {
			throw SourceException::create( 'forbidden', __( 'Importing requires an administrator who may post unfiltered HTML. With WP-CLI, pass --user=<administrator>.', 'staticberg' ) );
		}

		$sample_ids = array();
		$automatic  = array();
		$blocking   = array();
		foreach ( $this->existing_posts() as $post ) {
			// Merely viewing a new site creates some records, which must not make it count as having content.
			if ( DesignRecords::is_automatic( $post ) ) {
				$automatic[] = $post;
				continue;
			}
			if ( $this->is_untouched_sample( $post ) ) {
				$sample_ids[] = $post->ID;
			} else {
				$blocking[] = $post->post_type . ' "' . rawurldecode( $post->post_name ) . '"';
			}
		}
		foreach ( get_terms(
			array(
				'taxonomy'   => array( 'category', 'post_tag', 'wp_pattern_category' ),
				'hide_empty' => false,
			)
		) as $term ) {
			// The default category exists on every site, so it may be reused rather than blocking.
			if ( (int) get_option( 'default_category' ) !== $term->term_id ) {
				$blocking[] = $term->taxonomy . ' "' . rawurldecode( $term->slug ) . '"';
			}
		}

		if ( array() !== $blocking ) {
			throw SourceException::create(
				'site_not_empty',
				sprintf(
					/* translators: %s: list of existing content. */
					__( 'Import needs an empty site, but this site already has content: %s. Reset the site and try again.', 'staticberg' ),
					implode( ', ', array_slice( $blocking, 0, 5 ) ) . ( count( $blocking ) > 5 ? ', …' : '' )
				)
			);
		}

		return array(
			'samples'   => $sample_ids,
			'automatic' => $automatic,
		);
	}

	/**
	 * Lists every post-like record that counts as site content.
	 *
	 * @return \WP_Post[] Public content and design records in any status except auto-drafts.
	 */
	private function existing_posts(): array {
		return get_posts(
			array(
				'post_type'   => array_unique( array_merge( array_values( get_post_types( array( 'public' => true ) ) ), array_keys( DesignRecords::post_types() ) ) ),
				'post_status' => array_values( array_diff( get_post_stati(), array( 'auto-draft' ) ) ),
				'numberposts' => -1,
			)
		);
	}

	/**
	 * Recognizes a sample post that nobody has edited.
	 *
	 * @param \WP_Post $post Existing post.
	 * @return bool Whether it is one of WordPress's installation posts, unmodified since creation.
	 */
	private function is_untouched_sample( \WP_Post $post ): bool {
		return in_array( array( $post->post_type, $post->post_name ), self::SAMPLE_CONTENT, true ) && $post->post_date === $post->post_modified;
	}
}
