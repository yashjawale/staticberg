<?php
/**
 * Tests the markup conventions shared by asset discovery and URL rewriting.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Staticberg\Build\Markup;

/**
 * Verifies `srcset` splitting and image metadata detection.
 */
final class MarkupTest extends TestCase {
	/**
	 * Splits candidates and keeps their descriptors.
	 */
	public function test_parse_srcset_returns_urls_with_descriptors(): void {
		$this->assertSame(
			array(
				array(
					'url'        => '/a.jpg',
					'descriptor' => '1x',
				),
				array(
					'url'        => '/b.jpg',
					'descriptor' => '',
				),
			),
			Markup::parse_srcset( ' /a.jpg 1x, /b.jpg,, ' )
		);
	}

	/**
	 * Refuses a list containing a data URL, whose comma would create false candidates.
	 */
	public function test_parse_srcset_refuses_data_urls(): void {
		$this->assertNull( Markup::parse_srcset( '/a.jpg 1x, data:image/png;base64,AAAA 2x' ) );
	}

	/**
	 * Detects Open Graph and Twitter image metadata, but not other metadata or `<meta>` without content.
	 *
	 * @param string $markup   A `<meta>` element.
	 * @param bool   $expected Whether it carries an image URL.
	 */
	#[DataProvider( 'metadata_cases' )]
	public function test_is_image_metadata( string $markup, bool $expected ): void {
		$document = Markup::load_html( '<html><head>' . $markup . '</head></html>' );
		$meta     = $document?->getElementsByTagName( 'meta' )->item( 0 );

		$this->assertInstanceOf( \DOMElement::class, $meta );
		$this->assertSame( $expected, Markup::is_image_metadata( $meta ) );
	}

	/**
	 * Lists metadata elements and whether each carries an image.
	 *
	 * @return array<string, array{string, bool}> Element and expectation.
	 */
	public static function metadata_cases(): array {
		return array(
			'open graph'     => array( '<meta property="og:image" content="/a.png">', true ),
			'twitter card'   => array( '<meta name="Twitter:Image" content="/a.png">', true ),
			'other metadata' => array( '<meta property="og:title" content="Title">', false ),
			'no content'     => array( '<meta property="og:image">', false ),
		);
	}
}
