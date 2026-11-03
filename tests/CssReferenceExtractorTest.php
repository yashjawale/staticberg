<?php
/**
 * Tests extracting CSS asset references.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use Staticberg\Assets\CssReferenceExtractor;

/**
 * Verifies stylesheet imports and url() dependencies are found safely.
 */
final class CssReferenceExtractorTest extends TestCase {
	/**
	 * Finds imports, font files, and images while excluding comments and inline data.
	 */
	public function test_extracts_imports_and_url_references(): void {
		$css = '/* url(comment.png) */ @import "theme/base.css"; @import url("print.css") print; @font-face { src: url(../fonts/site.woff2) format("woff2"); } .hero { background: url("../images/hero image.png"); mask: url(data:image/svg+xml,AAAA); } .icon { background: url(#symbol); }';

		$this->assertEqualsCanonicalizing(
			array( 'theme/base.css', 'print.css', '../fonts/site.woff2', '../images/hero image.png' ),
			( new CssReferenceExtractor() )->extract( $css )
		);
	}
}
