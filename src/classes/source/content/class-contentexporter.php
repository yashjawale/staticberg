<?php
/**
 * Converts block markup from this site into portable source markup.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

/**
 * Applies every export-time rewrite to block markup: media, references to other entities, and own-site links.
 *
 * Posts, pages, templates, template parts, patterns, and navigation menus all go through here, so a
 * rule that makes markup portable applies to all of them.
 */
final class ContentExporter {
	/**
	 * Entities that exported markup has referenced, by kind.
	 *
	 * @var array<string, array<int, true>>
	 */
	private array $used = array();

	/**
	 * Creates an exporter.
	 *
	 * @param ExportedMedia                    $media       Collector of the uploaded files that markup uses.
	 * @param array<string, array<int,string>> $maps        Source key of each exportable entity, by kind and database ID; see {@see EntityReferences::to_portable()}.
	 * @param string                           $uploads_url Uploads base URL.
	 * @param string                           $home_url    The site's home URL.
	 */
	public function __construct(
		private readonly ExportedMedia $media,
		private readonly array $maps,
		private readonly string $uploads_url,
		private readonly string $home_url
	) {}

	/**
	 * Converts markup.
	 *
	 * @param string $content Block markup.
	 * @param string $file    Source path of the entity that holds it, named in diagnostics.
	 * @return string Portable markup.
	 * @throws SourceException With code `unsupported_feature` for a reference source cannot represent, or `missing_reference` when the markup points at media or an entity that is not exported.
	 */
	public function to_portable( string $content, string $file ): string {
		$problems = UnsupportedBlocks::find( $content );
		if ( array() !== $problems ) {
			throw SourceException::create( 'unsupported_feature', implode( ' ', $problems ), $file );
		}

		foreach ( MediaReferences::find_ids( $content ) as $attachment_id ) {
			$this->media->register_id( $attachment_id, $file );
		}
		foreach ( MediaReferences::find_upload_paths( $content, $this->uploads_url ) as $upload_path ) {
			$this->media->register_url( $upload_path, $file );
		}
		foreach ( EntityReferences::find_ids( $content ) as $reference ) {
			if ( ! isset( $this->maps[ $reference['kind'] ][ $reference['id'] ] ) ) {
				throw SourceException::create(
					'missing_reference',
					sprintf(
						/* translators: 1: kind of item such as "page", 2: its database ID. */
						__( 'It refers to a %1$s with ID %2$d that is not exported. Only published items without a password are exported; publish it or remove the reference.', 'staticberg' ),
						EntityReferences::name_of( $reference['kind'] ),
						$reference['id']
					),
					$file
				);
			}
			$this->used[ $reference['kind'] ][ $reference['id'] ] = true;
		}

		return SiteLinks::to_portable(
			EntityReferences::to_portable( MediaReferences::to_portable( $content, $this->uploads_url, $this->media->paths_by_id(), $this->media->renamed() ), $this->maps ),
			$this->home_url
		);
	}

	/**
	 * Converts the media and own-site links in a custom field's value.
	 *
	 * Unlike markup, a value may be a bare address, so each text is converted as if it were quoted.
	 * Numbers stay as they are, because nothing says which of them are database IDs.
	 *
	 * @param mixed  $value Field value.
	 * @param string $file  Source path of the item that holds it, named in diagnostics.
	 * @return mixed Portable value.
	 * @throws SourceException With code `missing_reference` when it points at media that cannot be exported.
	 */
	public function value_to_portable( mixed $value, string $file ): mixed {
		return CustomFields::map_text(
			$value,
			function ( string $text ) use ( $file ): string {
				$quoted = '"' . $text . '"';
				foreach ( MediaReferences::find_ids( $quoted ) as $attachment_id ) {
					$this->media->register_id( $attachment_id, $file );
				}
				foreach ( MediaReferences::find_upload_paths( $quoted, $this->uploads_url ) as $upload_path ) {
					$this->media->register_url( $upload_path, $file );
				}
				$quoted = MediaReferences::to_portable( $quoted, $this->uploads_url, $this->media->paths_by_id(), $this->media->renamed() );

				return substr( SiteLinks::to_portable( $quoted, $this->home_url ), 1, -1 );
			}
		);
	}

	/**
	 * Tells whether any converted markup referenced an entity.
	 *
	 * @param string $kind Entity kind, see {@see EntityReferences}.
	 * @param int    $id   Database ID.
	 * @return bool True when it was referenced.
	 */
	public function is_used( string $kind, int $id ): bool {
		return isset( $this->used[ $kind ][ $id ] );
	}
}
