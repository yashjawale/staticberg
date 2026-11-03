<?php
/**
 * Tests actionable export diagnostics.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Staticberg\Admin\Admin;
use Staticberg\Build\RenderException;

/**
 * Verifies common export failures map to useful, safe error categories.
 */
final class AdminDiagnosticsTest extends TestCase {
	/**
	 * Maps renderer, response, and asset failures to actionable messages.
	 *
	 * @param int    $failure_code Internal stable failure code.
	 * @param string $error_code   Expected allowlisted diagnostic code.
	 */
	#[DataProvider( 'actionable_error_provider' )]
	public function test_reports_actionable_export_failures( int $failure_code, string $error_code ): void {
		$admin        = Admin::get_instance();
		$reflection   = new \ReflectionClass( $admin );
		$error_method = $reflection->getMethod( 'get_actionable_export_error_code' );
		$mapped_code  = $error_method->invoke( $admin, new RenderException( 'Internal details must stay private.', $failure_code ) );

		$this->assertSame( $error_code, $mapped_code );
	}

	/**
	 * Provides failures and their expected safe diagnostics.
	 *
	 * @return array<string, array{int, string}> Test cases.
	 */
	public static function actionable_error_provider(): array {
		return array(
			'render request'       => array( 1, 'render_failed' ),
			'unsupported response' => array( 3, 'unsupported_content' ),
			'missing asset'        => array( 10, 'missing_asset' ),
			'unsafe asset path'    => array( 13, 'unsafe_asset' ),
			'oversized page'       => array( 36, 'response_too_large' ),
			'oversized asset'      => array( 37, 'response_too_large' ),
			'invalid homepage URL' => array( 5, 'invalid_url' ),
		);
	}
}
