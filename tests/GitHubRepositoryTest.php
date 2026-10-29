<?php
/**
 * Tests GitHub repository parsing and immutable archive URL handling.
 *
 * @package Staticberg\Tests
 */

namespace Staticberg\Tests;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Staticberg\PortableSource\GitHubRepository;

/**
 * Verifies GitHub-only repository parsing and rejects alternate hosts and URL tricks.
 */
final class GitHubRepositoryTest extends TestCase {
	/**
	 * Parses supported public repository URL forms and creates a commit archive URL.
	 */
	public function test_parses_https_github_repository_urls(): void {
		$repository = new GitHubRepository();
		$this->assertSame(
			array(
				'owner'      => 'Acme',
				'repository' => 'theme',
			),
			$repository->parse_repository( 'https://github.com/Acme/theme.git' )
		);
		$this->assertSame( 'https://api.github.com/repos/Acme/theme/zipball/' . str_repeat( 'a', 40 ), $repository->archive_url( 'https://github.com/Acme/theme', str_repeat( 'a', 40 ) ) );
	}

	/**
	 * Rejects non-GitHub hosts, credentials, and nested browser paths.
	 *
	 * @param string $repository Unsupported URL.
	 */
	#[DataProvider( 'unsupported_repositories' )]
	public function test_rejects_unsupported_repository_urls( string $repository ): void {
		$this->expectException( \InvalidArgumentException::class );
		( new GitHubRepository() )->parse_repository( $repository );
	}

	/**
	 * Supplies unsupported repository URL cases.
	 *
	 * @return array<string, array{string}> Invalid repository URLs.
	 */
	public static function unsupported_repositories(): array {
		return array(
			'other host'     => array( 'https://gitlab.com/acme/theme.git' ),
			'http'           => array( 'http://github.com/acme/theme' ),
			'credentials'    => array( 'https://user@github.com/acme/theme' ),
			'browser path'   => array( 'https://github.com/acme/theme/tree/main' ),
			'lookalike host' => array( 'https://github.com.evil.example/acme/theme' ),
		);
	}
}
