<?php
/**
 * Code highlighting tests.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Staticberg\CodeHighlighter;

/**
 * Covers that highlighting colors a sample without ever changing its text.
 */
final class CodeHighlighterTest extends TestCase {
	/**
	 * Gets the text a browser would show for highlighted HTML.
	 *
	 * @param string $html Escaped HTML.
	 * @return string
	 */
	private function text( string $html ): string {
		return html_entity_decode( (string) preg_replace( '/<[^>]*>/', '', $html ), ENT_QUOTES | ENT_HTML5 );
	}

	/**
	 * Tokens are marked and markup in the sample stays text.
	 */
	public function test_highlights_a_known_language(): void {
		$output = (string) CodeHighlighter::highlight( 'const a = &quot;&lt;script&gt;&quot;;', 'js' );

		$this->assertStringContainsString( '<span class="hl-keyword">const</span>', $output );
		$this->assertStringNotContainsString( '<script', $output );
		$this->assertSame( 'const a = "<script>";', $this->text( $output ) );
	}

	/**
	 * Sequences the highlighter would read as its own directions stay in the sample.
	 *
	 * @param string $code     Sample.
	 * @param string $language Language of the sample.
	 */
	#[DataProvider( 'markers' )]
	public function test_keeps_the_text( string $code, string $language ): void {
		$output = CodeHighlighter::highlight( htmlspecialchars( $code ), $language );

		$this->assertNotNull( $output );
		$this->assertSame( $code, $this->text( $output ) );
	}

	/**
	 * Lists samples that look like the highlighter's markers.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function markers(): array {
		return array(
			'addition'     => array( 'x = {+1 + 2+}', 'js' ),
			'deletion'     => array( '{- a comment -}', 'go' ),
			'emphasis'     => array( 'const {_id_} = row;', 'ts' ),
			'blur'         => array( 'a = {~b~}', 'python' ),
			'strong'       => array( '{* Smarty *}', 'html' ),
			'custom class' => array( 'f"{:x:}"', 'python' ),
			'embedded'     => array( '<script>let {_a_} = 1</script>', 'html' ),
			'diff'         => array( "-old {+x+}\n+new", 'diff' ),
		);
	}

	/**
	 * Line breaks written as elements become newlines, and shortcode brackets are escaped.
	 */
	public function test_reads_breaks_and_escapes_brackets(): void {
		$output = (string) CodeHighlighter::highlight( 'a = &#91;gallery]<br>b = 1', 'js' );

		$this->assertStringNotContainsString( '[', $output );
		$this->assertSame( "a = [gallery]\nb = 1", $this->text( $output ) );
	}

	/**
	 * The author's formatting stays where it was, with the tokens colored inside and around it.
	 *
	 * @param string $inner Contents of the element, with formatting.
	 */
	#[DataProvider( 'formatting' )]
	public function test_keeps_formatting( string $inner ): void {
		$output = (string) CodeHighlighter::highlight( $inner, 'js' );

		$this->assertStringContainsString( 'hl-keyword', $output );
		$this->assertSame( $this->text( $inner ), $this->text( $output ) );
		// Without the highlighter's spans, what is left is the author's markup, unchanged.
		$this->assertSame(
			html_entity_decode( $inner, ENT_QUOTES | ENT_HTML5 ),
			html_entity_decode( (string) preg_replace( '#</?span[^>]*>#', '', $output ), ENT_QUOTES | ENT_HTML5 )
		);
		// Every tag closes in the order it opened.
		$this->assertTrue( ( new \DOMDocument() )->loadXML( '<code>' . $output . '</code>' ) );
	}

	/**
	 * Lists formatting around, inside and across tokens.
	 *
	 * @return array<string, array{string}>
	 */
	public static function formatting(): array {
		return array(
			'a whole token'   => array( '<strong>const</strong> a = 1;' ),
			'part of a token' => array( 'const a = &quot;he<em>ll</em>o&quot;;' ),
			'across tokens'   => array( 'const <strong>a = 1; // no</strong>te' ),
			'the whole code'  => array( '<strong>const a = 1;</strong>' ),
			'nested'          => array( 'const <strong><em>a</em></strong> = é &lt; 2;' ),
			'a link'          => array( 'const a = <a href="https://example.com/?a=1&amp;b=2" title="x &gt; y">b</a>;' ),
			'a comment'       => array( 'const a<!-- x > y --> = 1;' ),
		);
	}

	/**
	 * An unknown language and a sample holding something other than code are left as they are.
	 */
	public function test_leaves_what_it_cannot_highlight(): void {
		$this->assertNull( CodeHighlighter::highlight( 'x', 'brainfuck' ) );
		$this->assertNull( CodeHighlighter::highlight( 'const a = 1<script>a()</script>', 'js' ) );
	}
}
