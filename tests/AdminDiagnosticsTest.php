<?php
/**
 * Tests actionable export diagnostics.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Staticberg\Admin;
use Staticberg\Build\RenderException;

/**
 * Verifies common export failures map to useful, safe error categories.
 */
final class AdminDiagnosticsTest extends TestCase {
	/**
	 * Maps renderer, response, and asset failures to actionable messages.
	 *
	 * @param string $failure_code Internal stable failure code.
	 * @param string $error_code   Expected allowlisted diagnostic code.
	 */
	#[DataProvider( 'actionable_error_provider' )]
	public function test_reports_actionable_export_failures( string $failure_code, string $error_code ): void {
		$admin        = Admin::get_instance();
		$reflection   = new \ReflectionClass( $admin );
		$error_method = $reflection->getMethod( 'get_actionable_export_error_code' );
		$mapped_code  = $error_method->invoke( $admin, new RenderException( $failure_code, 'Internal details must stay private.' ) );

		$this->assertSame( $error_code, $mapped_code );
	}

	/**
	 * Provides failures and their expected safe diagnostics.
	 *
	 * @return array<string, array{string, string}> Test cases.
	 */
	public static function actionable_error_provider(): array {
		return array(
			'render request'       => array( 'render_request_failed', 'render_failed' ),
			'unsupported response' => array( 'unsupported_content_type', 'unsupported_content' ),
			'missing asset'        => array( 'asset_request_failed', 'missing_asset' ),
			'unsafe asset path'    => array( 'unsafe_asset_path', 'unsafe_asset' ),
			'oversized page'       => array( 'response_too_large', 'response_too_large' ),
			'oversized asset'      => array( 'asset_too_large', 'response_too_large' ),
			'invalid homepage URL' => array( 'invalid_site_url', 'invalid_url' ),
		);
	}

	/**
	 * Names the failing page and its status, or says that it did not answer.
	 */
	public function test_names_the_page_that_failed_to_render(): void {
		$admin  = Admin::get_instance();
		$method = ( new \ReflectionClass( $admin ) )->getMethod( 'describe_failed_route' );

		$this->assertSame(
			'/a/ returned HTTP status 500.',
			$method->invoke(
				$admin,
				array(
					'route'  => '/a/',
					'status' => 500,
				)
			)
		);
		$this->assertSame(
			'No response for /a/.',
			$method->invoke(
				$admin,
				array(
					'route'  => '/a/',
					'status' => 0,
				)
			)
		);
		$this->assertSame( '', $method->invoke( $admin, null ) );
	}
}
