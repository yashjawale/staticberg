<?php
/**
 * Completes portable references in imported markup once every entity exists.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Replaces `kind:key` references with the importing site's database IDs.
 *
 * References cannot be resolved while records are created, because a page may point at a menu that
 * points back at the page. So records are inserted first, and the few that hold references are
 * updated here.
 */
final class ReferenceResolver {
	/**
	 * Creates a resolver.
	 *
	 * @param array<string, int> $ids Database ID by reference, such as `page:about` or `pattern:hero`.
	 */
	public function __construct( private readonly array $ids ) {}

	/**
	 * Resolves the references in the markup of the given records.
	 *
	 * @param int[] $post_ids IDs of imported posts, pages, patterns, menus, templates, and parts.
	 * @throws SourceException With code `import_failed` when WordPress rejects an update.
	 */
	public function resolve( array $post_ids ): void {
		// Resolving rewrites content that was just created, which is no edit worth a revision or a new modified time.
		// Keeping the modified time also keeps built feeds from depending on when the import ran.
		$no_revisions  = static fn(): int => 0;
		$keep_modified = static function ( array $data, array $postarr ): array {
			$post = get_post( (int) ( $postarr['ID'] ?? 0 ) );
			if ( $post instanceof \WP_Post ) {
				$data['post_modified']     = $post->post_modified;
				$data['post_modified_gmt'] = $post->post_modified_gmt;
			}

			return $data;
		};
		add_filter( 'wp_revisions_to_keep', $no_revisions );
		add_filter( 'wp_insert_post_data', $keep_modified, 10, 2 );
		try {
			foreach ( $post_ids as $post_id ) {
				$post = get_post( $post_id );
				if ( ! $post instanceof \WP_Post || array() === EntityReferences::find_portable( $post->post_content ) ) {
					continue;
				}

				$result = wp_update_post(
					wp_slash(
						array(
							'ID'           => $post_id,
							'post_content' => EntityReferences::to_wordpress( $post->post_content, $this->ids ),
						)
					),
					true
				);
				if ( is_wp_error( $result ) ) {
					throw SourceException::from_wp_error( $result, $post->post_type . ' "' . rawurldecode( $post->post_name ) . '"' );
				}
			}
		} finally {
			remove_filter( 'wp_revisions_to_keep', $no_revisions );
			remove_filter( 'wp_insert_post_data', $keep_modified );
		}
	}
}
