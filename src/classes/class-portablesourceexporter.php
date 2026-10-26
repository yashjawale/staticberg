<?php
/**
 * Exports the linked WordPress workspace into a new portable source directory.
 *
 * @package Staticberg
 */

namespace Staticberg;

/**
 * Merges managed workspace edits into a validated source snapshot without destructive sync.
 */
final class PortableSourceExporter {
	/**
	 * Exports managed content into a new source directory without replacing existing files.
	 *
	 * @param string $source_directory Existing portable source checkout used as the base.
	 * @param string $destination New output directory.
	 * @return array{created: int, updated: int, unchanged: int} Export summary.
	 * @throws \InvalidArgumentException When source identity, paths, or edit baselines conflict.
	 */
	public function export( string $source_directory, string $destination ): array {
		$source  = ( new PortableSourceReader() )->read( $source_directory );
		$site_id = $source['configuration']['site']['id'];
		if ( get_option( 'staticberg_source_identity', '' ) !== $site_id ) {
			throw new \InvalidArgumentException( 'This WordPress workspace is not linked to the supplied portable source site.' );
		}

		$source_index = array(
			'post' => array(),
			'page' => array(),
		);
		foreach ( array(
			'posts' => 'post',
			'pages' => 'page',
		) as $collection => $post_type ) {
			foreach ( $source[ $collection ] as $record ) {
				$source_index[ $post_type ][ $record['metadata']['id'] ] = $record;
			}
		}

		$summary = array(
			'created'   => 0,
			'updated'   => 0,
			'unchanged' => 0,
		);
		foreach ( array(
			'post' => 'posts',
			'page' => 'pages',
		) as $post_type => $collection ) {
			foreach ( $this->published_posts( $post_type ) as $post ) {
				if ( '1' === get_post_meta( $post->ID, '_staticberg_source_excluded', true ) ) {
					continue;
				}
				$portable_id = get_post_meta( $post->ID, '_staticberg_source_id', true );
				if ( ! is_string( $portable_id ) || '' === $portable_id ) {
					continue; // Existing content is included only after explicit adoption.
				}
				( new PortableIdMapper() )->find_post_id( $portable_id );
				$source_record = $source_index[ $post_type ][ $portable_id ] ?? null;
				$local_record  = $this->record_from_post( $post, $portable_id, $source_record );
				if ( ! isset( $source_index[ $post_type ][ $portable_id ] ) ) {
					if ( '' !== get_post_meta( $post->ID, '_staticberg_source_baseline', true ) ) {
						throw new \InvalidArgumentException( sprintf( 'Managed content "%s" was removed from source; export will not re-add it automatically.', $post->post_name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WordPress slug is used only in a diagnostic; CLI output escapes it.
					}
					$source[ $collection ][] = $local_record;
					++$summary['created'];
					continue;
				}

				$baseline = get_post_meta( $post->ID, '_staticberg_source_baseline', true );
				if ( ! is_string( $baseline ) || '' === $baseline ) {
					throw new \InvalidArgumentException( sprintf( 'Adopted content "%s" already exists in source but has no safe comparison baseline.', $post->post_name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WordPress slug is used only in a diagnostic; CLI output escapes it.
				}
				$source_hash = $this->content_hash( $this->wordpress_data_from_record( $source_record ) );
				$local_hash  = $this->content_hash( $this->wordpress_data_from_post( $post ) );
				if ( hash_equals( $baseline, $local_hash ) || hash_equals( $source_hash, $local_hash ) ) {
					++$summary['unchanged'];
					continue;
				}
				if ( ! hash_equals( $baseline, $source_hash ) ) {
					throw new \InvalidArgumentException( sprintf( 'Portable content "%s" has conflicting source and workspace edits.', $post->post_name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WordPress slug is used only in a diagnostic; CLI output escapes it.
				}

				$source[ $collection ] = $this->replace_record( $source[ $collection ], $local_record );
				++$summary['updated'];
			}
		}

		$local_theme = isset( $source['configuration']['theme']['path'] )
			? rtrim( realpath( $source_directory ), DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $source['configuration']['theme']['path'] )
			: null;
		( new PortableSourceWriter() )->write( $destination, $source, $local_theme );
		return $summary;
	}

	/**
	 * Reads published records in bounded, deterministic batches.
	 *
	 * @param string $post_type Supported WordPress content type.
	 * @return list<\WP_Post> Published posts/pages.
	 */
	private function published_posts( string $post_type ): array {
		$posts = array();
		$page  = 1;
		do {
			$query = new \WP_Query(
				array(
					'fields'                 => 'all',
					'no_found_rows'          => false,
					'order'                  => 'ASC',
					'orderby'                => 'ID',
					'paged'                  => $page,
					'post_status'            => 'publish',
					'post_type'              => $post_type,
					'posts_per_page'         => 100,
					'update_post_meta_cache' => true,
					'update_post_term_cache' => false,
				)
			);
			foreach ( $query->posts as $post ) {
				$posts[] = $post;
			}
			++$page;
		} while ( $query->max_num_pages >= $page );

		return $posts;
	}

	/**
	 * Converts one published WordPress post/page to portable content frontmatter and body.
	 *
	 * @param \WP_Post                                                    $post Published WordPress content.
	 * @param string                                                      $portable_id Stable Staticberg UUID.
	 * @param array{metadata: array<string, mixed>, content: string}|null $source_record Existing portable record, if any.
	 * @return array{metadata: array<string, mixed>, content: string} Portable content record.
	 */
	private function record_from_post( \WP_Post $post, string $portable_id, ?array $source_record ): array {
		$metadata = array(
			'id'     => $portable_id,
			'title'  => $post->post_title,
			'slug'   => $post->post_name,
			'date'   => $this->format_post_date( $post->post_date_gmt, $post->post_date ),
			'status' => 'published',
		);
		if ( '' !== $post->post_excerpt ) {
			$metadata['excerpt'] = $post->post_excerpt;
		}
		if ( '' !== $post->post_modified_gmt && '0000-00-00 00:00:00' !== $post->post_modified_gmt ) {
			$metadata['modified'] = $this->format_post_date( $post->post_modified_gmt, $post->post_modified );
		}
		if ( 0 !== (int) $post->menu_order ) {
			$metadata['menuOrder'] = (int) $post->menu_order;
		}
		if ( null !== $source_record ) {
			foreach ( $source_record['metadata'] as $field => $value ) {
				if ( ! array_key_exists( $field, $metadata ) && ! in_array( $field, array( 'id', 'title', 'slug', 'date', 'modified', 'status', 'excerpt', 'menuOrder' ), true ) ) {
					$metadata[ $field ] = $value;
				}
			}
		}
		return array(
			'metadata' => $metadata,
			'content'  => $post->post_content,
		);
	}

	/**
	 * Formats a WordPress local/GMT date as an explicit RFC 3339 timestamp.
	 *
	 * @param string $gmt_date Stored GMT date.
	 * @param string $local_date Stored local date.
	 * @return string RFC 3339 timestamp.
	 */
	private function format_post_date( string $gmt_date, string $local_date ): string {
		if ( '' !== $gmt_date && '0000-00-00 00:00:00' !== $gmt_date ) {
			return gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $gmt_date . ' UTC' ) );
		}
		return ( new \DateTimeImmutable( $local_date, wp_timezone() ) )->format( DATE_RFC3339 );
	}

	/**
	 * Converts source frontmatter into the same normalized fields used by importer baselines.
	 *
	 * @param array{metadata: array<string, mixed>, content: string} $record Portable content record.
	 * @return array<string, mixed> Normalized WordPress fields.
	 */
	private function wordpress_data_from_record( array $record ): array {
		$metadata = $record['metadata'];
		$date     = new \DateTimeImmutable( $metadata['date'] );
		return array(
			'post_content' => $record['content'],
			'post_date'    => $date->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' ),
			'post_excerpt' => $metadata['excerpt'] ?? '',
			'post_name'    => $metadata['slug'],
			'post_status'  => 'publish',
			'post_title'   => $metadata['title'],
			'menu_order'   => $metadata['menuOrder'] ?? 0,
		);
	}

	/**
	 * Converts current WordPress content to normalized fields for baseline comparison.
	 *
	 * @param \WP_Post $post Published WordPress content.
	 * @return array<string, mixed> Normalized WordPress fields.
	 */
	private function wordpress_data_from_post( \WP_Post $post ): array {
		return array(
			'post_content' => $post->post_content,
			'post_date'    => $post->post_date,
			'post_excerpt' => $post->post_excerpt,
			'post_name'    => $post->post_name,
			'post_status'  => $post->post_status,
			'post_title'   => $post->post_title,
			'menu_order'   => (int) $post->menu_order,
		);
	}

	/**
	 * Produces the same deterministic hash used by source import baselines.
	 *
	 * @param array<string, mixed> $data WordPress content fields.
	 * @return string SHA-256 digest.
	 * @throws \RuntimeException When fields cannot be encoded for comparison.
	 */
	private function content_hash( array $data ): string {
		$fields  = array(
			'post_content' => $data['post_content'] ?? '',
			'post_date'    => $data['post_date'] ?? '',
			'post_excerpt' => $data['post_excerpt'] ?? '',
			'post_name'    => $data['post_name'] ?? '',
			'post_status'  => $data['post_status'] ?? '',
			'post_title'   => $data['post_title'] ?? '',
			'menu_order'   => $data['menu_order'] ?? 0,
		);
		$encoded = wp_json_encode( $fields );
		if ( ! is_string( $encoded ) ) {
			throw new \RuntimeException( 'Portable content fields could not be encoded for conflict detection.' );
		}
		return hash( 'sha256', $encoded );
	}

	/**
	 * Replaces one record by stable ID while preserving deterministic collection order.
	 *
	 * @param list<array{metadata: array<string, mixed>, content: string}> $records Existing records.
	 * @param array{metadata: array<string, mixed>, content: string}       $replacement Updated record.
	 * @return list<array{metadata: array<string, mixed>, content: string}> Updated records.
	 * @throws \InvalidArgumentException When the source record disappeared.
	 */
	private function replace_record( array $records, array $replacement ): array {
		foreach ( $records as $index => $record ) {
			if ( $record['metadata']['id'] === $replacement['metadata']['id'] ) {
				$records[ $index ] = $replacement;
				return $records;
			}
		}
		throw new \InvalidArgumentException( 'A source record disappeared during export preflight.' );
	}
}
