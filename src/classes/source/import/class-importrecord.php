<?php
/**
 * Remembers how the last import from the admin screen went.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Keeps one record of an import in the database, where it outlives the request that ran it.
 *
 * A server or proxy can drop the request while PHP carries on, and a failed import leaves no trace the
 * emptiness check can rely on when it stopped before creating content. Resetting the site removes the record.
 */
final class ImportRecord {
	/**
	 * Option holding the record.
	 *
	 * @var string
	 */
	public const OPTION = 'staticberg_import_status';

	/**
	 * Records that an import is starting and has changed nothing yet.
	 *
	 * @param string $id Upload ID, by which the screen recognizes its own import.
	 */
	public static function start( string $id ): void {
		self::save(
			array(
				'id'      => $id,
				'status'  => 'running',
				'changed' => false,
				'message' => '',
			)
		);
	}

	/**
	 * Records that the site is about to change.
	 */
	public static function mark_changing(): void {
		self::update( array( 'changed' => true ) );
	}

	/**
	 * Records that the import completed.
	 */
	public static function succeed(): void {
		self::update( array( 'status' => 'succeeded' ) );
	}

	/**
	 * Records why the import failed.
	 *
	 * @param string $message Translated message for the screen.
	 */
	public static function fail( string $message ): void {
		self::update(
			array(
				'status'  => 'failed',
				'message' => $message,
			)
		);
	}

	/**
	 * Reads the record as it is in the database now, which another request may have changed.
	 *
	 * A status of `running` also remains after a request that was stopped; only its lock tells the two apart.
	 *
	 * @return array{id: string, status: 'running'|'succeeded'|'failed', changed: bool, message: string}|null The record, or null before any import.
	 */
	public static function find(): ?array {
		wp_cache_delete( self::OPTION, 'options' );
		$record = get_option( self::OPTION );

		return is_array( $record ) ? $record : null;
	}

	/**
	 * Refuses to import over what an earlier import left behind. Call this while holding the import lock.
	 *
	 * @throws SourceException With code `partial_import`.
	 */
	public static function assert_no_partial(): void {
		$record = self::find();
		if ( null !== $record && $record['changed'] && 'succeeded' !== $record['status'] ) {
			throw SourceException::create( 'partial_import', self::partial_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Becomes a JSON error message, which the app renders as text.
		}
	}

	/**
	 * Words what to do about a site that holds part of a source.
	 *
	 * @return string Translated message.
	 */
	public static function partial_message(): string {
		return __( 'An import stopped partway, so this site holds part of the source. Reset the site, including its uploads folder, before importing again.', 'staticberg' );
	}

	/**
	 * Changes fields of the record.
	 *
	 * @param array<string, bool|string> $fields Fields to replace.
	 */
	private static function update( array $fields ): void {
		$record = self::find();
		if ( null !== $record ) {
			self::save( array_merge( $record, $fields ) );
		}
	}

	/**
	 * Stores the record.
	 *
	 * @param array<string, bool|string> $record Record.
	 */
	private static function save( array $record ): void {
		update_option( self::OPTION, $record, false );
	}
}
