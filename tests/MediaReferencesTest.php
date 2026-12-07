<?php
/**
 * Tests conversion of media references in block markup.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\Source\MediaReferences;

/**
 * Verifies IDs and upload URLs become portable media paths and return to WordPress form.
 */
final class MediaReferencesTest extends TestCase {
	private const UPLOADS = 'https://author.test/wp-content/uploads';
	private const PATH    = 'public/media/2026/10/photo.jpg';

	/**
	 * Returns an image block as the editor saves it.
	 *
	 * @param int    $id  Attachment ID.
	 * @param string $url Image URL.
	 * @return string Block markup.
	 */
	private function image_block( int $id, string $url ): string {
		return '<!-- wp:image {"id":' . $id . ',"sizeSlug":"large","linkDestination":"none"} -->' . "\n"
			. '<figure class="wp-block-image size-large"><img src="' . $url . '" alt="A \"quoted\" photo" class="wp-image-' . $id . '"/></figure>' . "\n"
			. '<!-- /wp:image -->';
	}

	/**
	 * Replaces IDs, classes, and URLs, and restores them for a site with different IDs and URLs.
	 */
	public function test_round_trips_to_a_site_with_different_ids_and_upload_url(): void {
		$original = $this->image_block( 123, self::UPLOADS . '/2026/10/photo-1024x683.jpg' );
		$portable = MediaReferences::to_portable( $original, self::UPLOADS, array( 123 => self::PATH ) );

		$this->assertStringContainsString( '{"id":"' . self::PATH . '","sizeSlug":"large"', $portable );
		$this->assertStringContainsString( 'class="wp-image-' . self::PATH . '"', $portable );
		$this->assertStringContainsString( 'src="public/media/2026/10/photo-1024x683.jpg"', $portable );
		$this->assertStringNotContainsString( 'author.test', $portable );
		$this->assertStringNotContainsString( '123', $portable );

		$restored = MediaReferences::to_wordpress( $portable, 'https://other.test/uploads', array( self::PATH => 9 ) );
		$this->assertSame( $this->image_block( 9, 'https://other.test/uploads/2026/10/photo-1024x683.jpg' ), $restored );
	}

	/**
	 * Matches URLs authored over http against an https site and keeps surrounding markup exact.
	 */
	public function test_ignores_url_scheme_and_preserves_unrelated_escaped_attributes(): void {
		$content  = '<!-- wp:paragraph {"content":"a\\\\b \\u0022q\\u0022"} --><p style="background:url(http://author.test/wp-content/uploads/bg.png)">x</p><!-- /wp:paragraph -->';
		$portable = MediaReferences::to_portable( $content, self::UPLOADS, array() );

		$this->assertSame( str_replace( 'http://author.test/wp-content/uploads/', 'public/media/', $content ), $portable );
		$this->assertSame( array( 'bg.png' ), MediaReferences::find_upload_paths( $content, self::UPLOADS ) );
	}

	/**
	 * Leaves URLs that are visible text, or that belong to other hosts, untouched.
	 */
	public function test_does_not_rewrite_visible_text_or_other_sites(): void {
		$content = '<p>See https://author.test/wp-content/uploads/a.png and "https://cdn.test/wp-content/uploads/a.png"</p>';

		$this->assertSame( $content, MediaReferences::to_portable( $content, self::UPLOADS, array() ) );
		$this->assertSame( $content, MediaReferences::to_wordpress( $content, self::UPLOADS, array() ) );
	}

	/**
	 * Finds every attachment ID that the markup depends on.
	 */
	public function test_finds_ids_from_media_blocks_and_image_classes_only(): void {
		$content = $this->image_block( 7, 'https://author.test/a.jpg' )
			. '<!-- wp:media-text {"mediaId":42,"mediaType":"image"} --><div><img class="wp-image-42"/></div><!-- /wp:media-text -->'
			. '<!-- wp:navigation-link {"id":99,"kind":"post-type"} /-->';

		$this->assertSame( array( 7, 42 ), MediaReferences::find_ids( $content ) );
	}

	/**
	 * Reports portable references so the reader can check each file exists.
	 */
	public function test_finds_portable_references(): void {
		$portable = MediaReferences::to_portable(
			$this->image_block( 123, self::UPLOADS . '/2026/10/photo-1024x683.jpg' ),
			self::UPLOADS,
			array( 123 => self::PATH )
		);

		$this->assertSame( array( self::PATH ), MediaReferences::find_portable_ids( $portable ) );
		$this->assertContains( 'public/media/2026/10/photo-1024x683.jpg', MediaReferences::find_portable_urls( $portable ) );
	}

	/**
	 * Writes a size under the name import will give it.
	 */
	public function test_renames_referenced_files(): void {
		$portable = MediaReferences::to_portable(
			'<img src="' . self::UPLOADS . '/2026/10/big-1024x683.jpg"/>',
			self::UPLOADS,
			array(),
			array( '2026/10/big-1024x683.jpg' => '2026/10/big-scaled-1024x683.jpg' )
		);

		$this->assertSame( '<img src="public/media/2026/10/big-scaled-1024x683.jpg"/>', $portable );
	}

	/**
	 * Accepts a generated size as a reference to its main file.
	 */
	public function test_generated_sizes_resolve_to_main_file(): void {
		$this->assertSame(
			array( 'public/media/a/photo-300x200.png', 'public/media/a/photo.png' ),
			MediaReferences::main_file_candidates( 'public/media/a/photo-300x200.png' )
		);
		$this->assertSame( array( 'public/media/a/photo.png' ), MediaReferences::main_file_candidates( 'public/media/a/photo.png' ) );
	}
}
