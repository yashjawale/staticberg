<?php
/**
 * Writes source files into a directory, refusing unsafe or colliding paths.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Collects a snapshot's files under one root and guarantees each source path is written once.
 */
final class SourceWriter {
	/**
	 * Paths written so far, keyed by their case-folded form.
	 *
	 * @var array<string, string>
	 */
	private array $written = array();

	/**
	 * Creates a writer.
	 *
	 * @param string $root Existing directory that receives the files.
	 */
	public function __construct( private readonly string $root ) {}

	/**
	 * Writes a text file.
	 *
	 * @param string $path     Relative source path.
	 * @param string $contents File contents.
	 * @throws SourceException With code `invalid_path` or `path_collision` for unusable paths, or `io_error` when writing fails.
	 */
	public function write( string $path, string $contents ): void {
		$this->claim( $path );
		SourceFilesystem::write_file( $this->root . '/' . $path, $contents );
	}

	/**
	 * Copies an existing file, such as an uploaded image, into the snapshot.
	 *
	 * @param string $path Relative source path.
	 * @param string $from Absolute path of the file to copy.
	 * @throws SourceException With code `invalid_path` or `path_collision` for unusable paths, or `io_error` when copying fails.
	 */
	public function copy( string $path, string $from ): void {
		$this->claim( $path );
		SourceFilesystem::copy_file( $from, $this->root . '/' . $path );
	}

	/**
	 * Reserves a path, rejecting unsafe names and collisions that a case-insensitive filesystem would merge.
	 *
	 * @param string $path Relative source path.
	 * @throws SourceException With code `invalid_path` or `path_collision`.
	 */
	private function claim( string $path ): void {
		SourcePath::assert_safe( $path );

		$key = mb_strtolower( $path );
		if ( isset( $this->written[ $key ] ) ) {
			throw SourceException::create(
				'path_collision',
				sprintf(
					/* translators: %s: source path of the other entity. */
					__( 'Two entities map to this path (also %s), including differences only in letter case. Rename one of them.', 'staticberg' ),
					$this->written[ $key ]
				),
				$path
			);
		}
		$this->written[ $key ] = $path;
	}
}
