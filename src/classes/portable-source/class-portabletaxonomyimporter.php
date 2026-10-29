<?php
/**
 * Imports stable category/tag entities into WordPress taxonomies.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

use Staticberg\Cli\CLI;

/**
 * Preflights taxonomy conflicts and manages term identity/baselines for source import.
 */
final class PortableTaxonomyImporter {
	/**
	 * Term metadata key for the last imported source baseline.
	 *
	 * @var string
	 */
	private const BASELINE_META = '_staticberg_source_baseline';

	/**
	 * Preflights taxonomy records without changing WordPress.
	 *
	 * @param array<string, mixed> $entities Validated shared entities, or an empty array.
	 * @return list<array<string, mixed>> Planned term writes.
	 * @throws \InvalidArgumentException When a slug collision or divergent edit is found.
	 */
	public function prepare( array $entities ): array {
		if ( array() === $entities ) {
			return array();
		}
		$entities = ( new PortableEntityDocument() )->validate( $entities );
		$mapper   = new PortableTermMapper();
		$plan     = array();
		foreach ( array(
			'categories' => 'category',
			'tags'       => 'post_tag',
		) as $collection => $taxonomy ) {
			foreach ( $entities[ $collection ] as $record ) {
				$portable_id = $record['id'];
				$existing    = $mapper->find( $portable_id );
				$parent_id   = $record['parentId'] ?? null;
				$term_id     = 0;
				$baseline    = '';
				if ( null === $existing ) {
					$slug_collision = get_term_by( 'slug', $record['slug'], $taxonomy );
					if ( $slug_collision instanceof \WP_Term ) {
						throw new \InvalidArgumentException( sprintf( 'The %s slug "%s" is already used by unrelated WordPress taxonomy data.', $taxonomy, $record['slug'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Taxonomy and slug come from validated records; CLI adapters escape diagnostics.
					}
					$action = 'create';
				} else {
					$term_id = $existing['term_id'];
					if ( $taxonomy !== $existing['taxonomy'] ) {
						throw new \InvalidArgumentException( 'A portable entity ID is mapped to a different WordPress taxonomy.' );
					}
					$term = get_term( $term_id, $taxonomy );
					if ( ! $term instanceof \WP_Term ) {
						throw new \InvalidArgumentException( 'A mapped WordPress taxonomy term is missing.' );
					}
					$baseline      = get_term_meta( $term_id, self::BASELINE_META, true );
					$current       = $this->term_record( $term );
					$current_hash  = $this->term_hash( $current );
					$incoming_hash = $this->term_hash( $record );
					if ( ! is_string( $baseline ) || '' === $baseline ) {
						if ( hash_equals( $current_hash, $incoming_hash ) ) {
							$action = 'converged';
						} else {
							throw new \InvalidArgumentException( 'A managed taxonomy term has no import baseline and differs from source.' );
						}
					} elseif ( hash_equals( $baseline, $current_hash ) ) {
						$action = hash_equals( $baseline, $incoming_hash ) ? 'unchanged' : 'update';
					} elseif ( hash_equals( $baseline, $incoming_hash ) ) {
						$action = 'local-only';
					} elseif ( hash_equals( $current_hash, $incoming_hash ) ) {
						$action = 'converged';
					} else {
						throw new \InvalidArgumentException( sprintf( 'Taxonomy term "%s" has conflicting local and incoming edits.', $record['slug'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Slug comes from validated source data; CLI adapters escape diagnostics.
					}
				}
				$plan[] = array(
					'action'        => $action,
					'baseline'      => $baseline,
					'data'          => $record,
					'id'            => $portable_id,
					'parent_id'     => $parent_id,
					'taxonomy'      => $taxonomy,
					'term_id'       => $term_id,
					'incoming_hash' => $this->term_hash( $record ),
				);
			}
		}
		return $plan;
	}

	/**
	 * Applies prepared taxonomy writes and returns source-ID mappings for content assignment.
	 *
	 * @param list<array<string, mixed>>                                                                                                                                             $plan Prepared taxonomy plan.
	 * @param array{term_map: array<string, array{term_id: int, taxonomy: string}>, created: list<array{term_id: int, taxonomy: string}>, backups: array<int, array<string, mixed>>} $result Mutable mappings and rollback state.
	 * @throws \InvalidArgumentException When a category dependency cannot be resolved.
	 */
	public function apply( array $plan, array &$result ): void {
		foreach ( $plan as $item ) {
			if ( 0 < $item['term_id'] ) {
				$result['term_map'][ $item['id'] ] = array(
					'term_id'  => $item['term_id'],
					'taxonomy' => $item['taxonomy'],
				);
			}
		}

		$pending = array_values( array_filter( $plan, static fn( array $item ): bool => 'category' === $item['taxonomy'] && 'create' === $item['action'] ) );
		while ( array() !== $pending ) {
			$next_pending = array();
			$progress     = false;
			foreach ( $pending as $item ) {
				if ( null !== $item['parent_id'] && ! isset( $result['term_map'][ $item['parent_id'] ] ) ) {
					$next_pending[] = $item;
					continue;
				}
				$this->apply_item( $item, $result );
				$progress = true;
			}
			if ( ! $progress ) {
				throw new \InvalidArgumentException( 'A category parent could not be resolved during import.' );
			}
			$pending = $next_pending;
		}

		foreach ( $plan as $item ) {
			if ( 'category' === $item['taxonomy'] && 'create' === $item['action'] ) {
				continue;
			}
			$this->apply_item( $item, $result );
		}
	}

	/**
	 * Reverses term creates/updates if a later content import operation fails.
	 *
	 * @param array{created: list<array{term_id: int, taxonomy: string}>, backups: array<int, array<string, mixed>>} $state Applied term rollback state.
	 * @return bool Whether every changed term was restored successfully.
	 */
	public function rollback( array $state ): bool {
		$success = true;
		foreach ( array_reverse( $state['created'] ) as $created ) {
			$deleted = wp_delete_term( $created['term_id'], $created['taxonomy'] );
			if ( is_wp_error( $deleted ) || false === $deleted || null === $deleted ) {
				$success = false;
			}
		}
		foreach ( $state['backups'] as $term_id => $backup ) {
			$restored = wp_update_term( $term_id, $backup['taxonomy'], $backup['data'] );
			if ( is_wp_error( $restored ) ) {
				$success = false;
			}
			update_term_meta( $term_id, self::BASELINE_META, $backup['baseline'] );
			if ( get_term_meta( $term_id, self::BASELINE_META, true ) !== $backup['baseline'] ) {
				$success = false;
			}
		}
		return $success;
	}

	/**
	 * Applies one prepared term operation and updates mappings/rollback state.
	 *
	 * @param array<string, mixed>                                                                                                                                                   $item Prepared taxonomy item.
	 * @param array{term_map: array<string, array{term_id: int, taxonomy: string}>, created: list<array{term_id: int, taxonomy: string}>, backups: array<int, array<string, mixed>>} $state Mutable operation state.
	 * @throws \InvalidArgumentException When a parent reference cannot be resolved.
	 * @throws \RuntimeException When WordPress rejects term writes.
	 */
	private function apply_item( array $item, array &$state ): void {
		$term_id = $item['term_id'];
		$data    = $item['data'];
		$parent  = null === $item['parent_id'] ? 0 : ( $state['term_map'][ $item['parent_id'] ]['term_id'] ?? 0 );
		if ( null !== $item['parent_id'] && 0 === $parent ) {
			throw new \InvalidArgumentException( 'A category parent could not be resolved during import.' );
		}
		$term_data = array(
			'description' => $data['description'] ?? '',
			'name'        => $data['name'],
			'parent'      => $parent,
			'slug'        => $data['slug'],
		);
		if ( 'unchanged' === $item['action'] || 'local-only' === $item['action'] ) {
			$state['term_map'][ $item['id'] ] = array(
				'term_id'  => $term_id,
				'taxonomy' => $item['taxonomy'],
			);
			return;
		}
		if ( 'create' === $item['action'] ) {
			$created = wp_insert_term( $data['name'], $item['taxonomy'], $term_data );
			if ( is_wp_error( $created ) || ! is_array( $created ) || empty( $created['term_id'] ) ) {
				$error = is_wp_error( $created ) ? ': ' . $created->get_error_message() : '.';
				throw new \RuntimeException( 'WordPress could not create a portable taxonomy term' . $error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve WordPress failure internally; CLI boundary escapes diagnostic output.
			}
			$term_id            = (int) $created['term_id'];
			$state['created'][] = array(
				'term_id'  => $term_id,
				'taxonomy' => $item['taxonomy'],
			);
			( new PortableTermMapper() )->assign( $term_id, $item['id'] );
		} elseif ( 'update' === $item['action'] ) {
			$term = get_term( $term_id, $item['taxonomy'] );
			if ( ! $term instanceof \WP_Term ) {
				throw new \RuntimeException( 'A portable taxonomy term disappeared after preflight.' );
			}
			$state['backups'][ $term_id ] = array(
				'data'     => array(
					'description' => $term->description,
					'name'        => $term->name,
					'parent'      => (int) $term->parent,
					'slug'        => $term->slug,
				),
				'baseline' => $item['baseline'],
				'taxonomy' => $item['taxonomy'],
			);
			$updated                      = wp_update_term( $term_id, $item['taxonomy'], $term_data );
			if ( is_wp_error( $updated ) ) {
				throw new \RuntimeException( 'WordPress could not update a portable taxonomy term: ' . $updated->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve WordPress failure internally; CLI boundary escapes diagnostic output.
			}
		} elseif ( 'converged' === $item['action'] ) {
			$state['backups'][ $term_id ] = array(
				'data'     => $this->term_data_for_rollback( $term_id, $item['taxonomy'] ),
				'baseline' => $item['baseline'],
				'taxonomy' => $item['taxonomy'],
			);
		}
		if ( in_array( $item['action'], array( 'create', 'update', 'converged' ), true ) ) {
			update_term_meta( $term_id, self::BASELINE_META, $item['incoming_hash'] );
			if ( get_term_meta( $term_id, self::BASELINE_META, true ) !== $item['incoming_hash'] ) {
				throw new \RuntimeException( 'A portable taxonomy import baseline could not be saved.' );
			}
		}
		$state['term_map'][ $item['id'] ] = array(
			'term_id'  => $term_id,
			'taxonomy' => $item['taxonomy'],
		);
	}

	/**
	 * Returns current portable term data for baseline comparisons.
	 *
	 * @param \WP_Term $term Existing WordPress term.
	 * @return array<string, mixed> Normalized portable term record.
	 * @throws \InvalidArgumentException When its parent category is not source-mapped.
	 */
	private function term_record( \WP_Term $term ): array {
		$record = array(
			'id'          => get_term_meta( $term->term_id, '_staticberg_source_id', true ),
			'name'        => $term->name,
			'slug'        => $term->slug,
			'description' => $term->description,
		);
		if ( 'category' === $term->taxonomy && 0 < (int) $term->parent ) {
			$parent_id = get_term_meta( (int) $term->parent, '_staticberg_source_id', true );
			if ( ! is_string( $parent_id ) || ! wp_is_uuid( $parent_id, 4 ) ) {
				throw new \InvalidArgumentException( 'A mapped category has an unlinked WordPress parent category.' );
			}
			$record['parentId'] = $parent_id;
		}
		return $record;
	}

	/**
	 * Converts the current mapped term to the field array accepted during rollback.
	 *
	 * @param int    $term_id WordPress term ID.
	 * @param string $taxonomy WordPress taxonomy.
	 * @return array<string, mixed> Rollback term fields.
	 * @throws \RuntimeException When the mapped term disappeared.
	 */
	private function term_data_for_rollback( int $term_id, string $taxonomy ): array {
		$term = get_term( $term_id, $taxonomy );
		if ( ! $term instanceof \WP_Term ) {
			throw new \RuntimeException( 'A portable taxonomy term disappeared during import.' );
		}
		return array(
			'description' => $term->description,
			'name'        => $term->name,
			'parent'      => (int) $term->parent,
			'slug'        => $term->slug,
		);
	}

	/**
	 * Hashes stable term fields without WordPress database IDs.
	 *
	 * @param array<string, mixed> $record Portable term data.
	 * @return string SHA-256 digest.
	 */
	private function term_hash( array $record ): string {
		$fields = array(
			'name'        => $record['name'],
			'slug'        => $record['slug'],
			'description' => $record['description'] ?? '',
			'parentId'    => $record['parentId'] ?? null,
		);
		return hash( 'sha256', (string) wp_json_encode( $fields ) );
	}
}
