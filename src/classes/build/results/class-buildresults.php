<?php
/**
 * Groups what a build found into problems a person can act on.
 *
 * @package Staticberg
 */

namespace Staticberg\Build;

/**
 * Turns per-page warnings, failures, and validation findings into one entry per problem.
 *
 * It needs no WordPress. A broken link in a footer is found on every page but is one problem.
 */
final class BuildResults {
	/** Problems that stop the site from being downloaded. */
	public const MUST_FIX = 'must_fix';

	/** Features that are on the site but will not work without WordPress. */
	public const UNSUPPORTED = 'unsupported';

	/** Changes the build made on its own. */
	public const ADJUSTED = 'adjusted';

	/** Pages listed for one problem. */
	private const LISTED_ROUTES = 5;

	/** Warning codes that report a change the build made. */
	private const ADJUSTMENTS = array( 'author_archive_link_removed', 'admin_link_removed', 'date_archive_link_removed', 'unexported_internal_route_link', 'unsupported_feed_entries_filtered', 'unsupported_sitemap_urls_filtered' );

	/** Failure and finding codes about a file, whose image size variants are the same problem. */
	private const FILE_CODES = array( 'missing_asset', 'asset_request_failed', 'asset_too_large', 'unsafe_asset_path' );

	/**
	 * Groups a build's results.
	 *
	 * @param list<array{code: string, route: string, target?: string}>                             $warnings        Manifest warnings; a link that will not work names its address.
	 * @param list<array{code: string, route: string, target: string, tag: string}>                 $link_details    Which link caused each link warning.
	 * @param array<string, array{code: string, target: string, status: int, routes: list<string>}> $failures Pages and assets that could not be built.
	 * @param list<array{code: string, path: string, target: string}>                               $findings        Validation findings.
	 * @param string                                                                                $destination_url Public URL the site was built for.
	 * @return list<array{category: string, code: string, target: string, status: int, routes: list<string>, count: int}> Problems, the blocking ones first.
	 */
	public function group( array $warnings, array $link_details, array $failures, array $findings, string $destination_url ): array {
		$groups = array();
		// What already failed would be reported a second time as a link or asset the output does not have.
		$failed = array();
		foreach ( $failures as $failure ) {
			$is_file = in_array( $failure['code'], self::FILE_CODES, true );
			$target  = $is_file ? '/' . ltrim( $failure['target'], '/' ) : $failure['target'];
			$failed[ $is_file ? $this->original_file( $target ) : $this->route_address( $failure['routes'][0] ?? '' ) ] = true;
			foreach ( $failure['routes'] as $route ) {
				$this->add( $groups, self::MUST_FIX, $failure['code'], $is_file ? $this->original_file( $target ) : $target, $route, $failure['status'] );
			}
		}

		$blocked = array();
		foreach ( $findings as $finding ) {
			$target = $this->relative_target( $finding['target'], $destination_url );
			$path   = (string) preg_replace( '/[?#].*$/', '', $target );
			if ( in_array( $finding['code'], self::FILE_CODES, true ) ) {
				$target = $this->original_file( $path );
				$path   = $target;
			}
			if ( isset( $failed[ $path ] ) ) {
				continue;
			}
			$blocked[ $path ] = true;
			$this->add( $groups, self::MUST_FIX, $finding['code'], $target, $finding['path'] );
		}

		// A link in the page's head is metadata no visitor follows.
		$visible = array();
		$targets = array();
		foreach ( $link_details as $detail ) {
			// A warning names either its page, or its page and one address.
			foreach ( array( $detail['code'] . '|' . $detail['route'], $detail['code'] . '|' . $detail['route'] . '|' . $detail['target'] ) as $key ) {
				$visible[ $key ] ??= false;
				$visible[ $key ]   = $visible[ $key ] || 'link' !== $detail['tag'];
			}
			if ( 'link' !== $detail['tag'] ) {
				$targets[ $detail['code'] ][ $detail['target'] ] = true;
			}
		}
		foreach ( $warnings as $warning ) {
			$code = $warning['code'];
			$key  = $code . '|' . $warning['route'] . ( isset( $warning['target'] ) ? '|' . $warning['target'] : '' );
			if ( 'optional_route_not_found' === $code || false === ( $visible[ $key ] ?? true ) ) {
				continue;
			}
			// One address shared by every report is worth naming; several are not.
			$target = $warning['target'] ?? ( 1 === count( $targets[ $code ] ?? array() ) ? (string) array_key_first( $targets[ $code ] ) : '' );
			$target = $this->relative_target( $target, $destination_url );
			if ( isset( $blocked[ (string) preg_replace( '/[?#].*$/', '', $target ) ] ) ) {
				continue;
			}
			$this->add( $groups, in_array( $code, self::ADJUSTMENTS, true ) ? self::ADJUSTED : self::UNSUPPORTED, $code, $target, $warning['route'] );
		}

		$order = array(
			self::MUST_FIX    => 0,
			self::UNSUPPORTED => 1,
			self::ADJUSTED    => 2,
		);
		foreach ( $groups as &$group ) {
			$group['count']  = count( $group['routes'] );
			$group['routes'] = array_slice( array_keys( $group['routes'] ), 0, self::LISTED_ROUTES );
		}
		unset( $group );
		usort(
			$groups,
			static fn( array $a, array $b ): int => array( $order[ $a['category'] ], -$a['count'], $a['code'], $a['target'] ) <=> array( $order[ $b['category'] ], -$b['count'], $b['code'], $b['target'] )
		);

		return $groups;
	}

	/**
	 * Tells whether any problem stops the site from being downloaded.
	 *
	 * @param list<array{category: string}> $groups Result of {@see self::group()}.
	 * @return bool True with a blocking problem.
	 */
	public static function has_problems( array $groups ): bool {
		return in_array( self::MUST_FIX, array_column( $groups, 'category' ), true );
	}

	/**
	 * Adds one occurrence to its problem.
	 *
	 * @param array<string, array<string, mixed>> $groups   Problems by key, updated.
	 * @param string                              $category One of the category constants.
	 * @param string                              $code     Warning, failure, or finding code.
	 * @param string                              $target   Address that is wrong, or an empty string.
	 * @param string                              $route    Output path it was found in.
	 * @param int                                 $status   HTTP status of a failed page.
	 */
	private function add( array &$groups, string $category, string $code, string $target, string $route, int $status = 0 ): void {
		$key = $category . '|' . $code . '|' . $target;
		if ( ! isset( $groups[ $key ] ) ) {
			$groups[ $key ] = array(
				'category' => $category,
				'code'     => $code,
				'target'   => $target,
				'status'   => $status,
				'routes'   => array(),
			);
		}
		$groups[ $key ]['routes'][ $route ] = true;
	}

	/**
	 * Shortens an address on the destination to its path within the site.
	 *
	 * @param string $target          Address as found.
	 * @param string $destination_url Public URL the site was built for.
	 * @return string Path beginning with `/`, or the address unchanged when it is elsewhere.
	 */
	private function relative_target( string $target, string $destination_url ): string {
		$base = rtrim( $destination_url, '/' );

		return str_starts_with( $target, $base . '/' ) ? substr( $target, strlen( $base ) ) : $target;
	}

	/**
	 * Names the file a generated image size was made from.
	 *
	 * @param string $path File path.
	 * @return string The path without a `-300x200` size suffix.
	 */
	private function original_file( string $path ): string {
		return (string) preg_replace( '/-\d+x\d+(?=\.[a-z0-9]+$)/i', '', $path );
	}

	/**
	 * Returns the address a route is linked by.
	 *
	 * @param string $route Output path.
	 * @return string Path beginning with `/`.
	 */
	private function route_address( string $route ): string {
		return '/' . preg_replace( '#(^|/)index\.html$#', '$1', $route );
	}
}
