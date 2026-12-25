<?php
/**
 * Tests splitting route queries into page numbers and static paths.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Staticberg\Build\QueryRouteMapper;

/**
 * Verifies the page-number handling every route reader shares.
 */
final class QueryRouteMapperTest extends TestCase {
	/**
	 * Separates a valid page number from the other query arguments.
	 */
	public function test_resolve_splits_paged_from_remaining_arguments(): void {
		$resolved = ( new QueryRouteMapper() )->resolve(
			array(
				'paged' => '3',
				's'     => 'term',
			)
		);

		$this->assertSame( 3, $resolved['paged'] );
		$this->assertSame( array( 's' => 'term' ), $resolved['remaining'] );
	}

	/**
	 * Names folders with the characters of a non-Latin slug, not its percent-encoded stored form.
	 */
	public function test_decodes_stored_slugs(): void {
		$this->assertSame( 'परिचय/日本', ( new QueryRouteMapper() )->decode_slug_path( '%e0%a4%aa%e0%a4%b0%e0%a4%bf%e0%a4%9a%e0%a4%af/%e6%97%a5%e6%9c%ac/' ) );
	}

	/**
	 * Ignores page numbers that are not a positive integer above one, but still removes the argument.
	 *
	 * @param mixed $paged Raw `paged` value.
	 */
	#[DataProvider( 'ignored_page_numbers' )]
	public function test_resolve_ignores_invalid_page_numbers( mixed $paged ): void {
		$resolved = ( new QueryRouteMapper() )->resolve( array( 'paged' => $paged ) );

		$this->assertSame( 0, $resolved['paged'] );
		$this->assertSame( array(), $resolved['remaining'] );
		$this->assertNull( $resolved['path'] );
	}

	/**
	 * Lists page numbers that do not produce a `page/N` route.
	 *
	 * @return array<string, array{mixed}> Raw values.
	 */
	public static function ignored_page_numbers(): array {
		return array(
			'first page' => array( '1' ),
			'zero'       => array( '0' ),
			'negative'   => array( '-2' ),
			'text'       => array( 'two' ),
			'array'      => array( array( '2' ) ),
		);
	}
}
