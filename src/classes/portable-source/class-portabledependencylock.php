<?php
/**
 * Validates and serializes exact portable runtime dependency resolutions.
 *
 * @package Staticberg
 */

namespace Staticberg\PortableSource;

/**
 * Keeps resolved build versions separate from human-maintained dependency requests.
 */
final class PortableDependencyLock {
	/**
	 * Validates a version-one dependency lock document.
	 *
	 * @param array<string, mixed> $lock Decoded dependency lock.
	 * @return array<string, mixed> Normalized exact resolutions.
	 * @throws \InvalidArgumentException When a version, dependency, or field is invalid.
	 */
	public function validate( array $lock ): array {
		$this->assert_keys( $lock, array( 'formatVersion', 'wordpressVersion', 'phpVersion', 'staticbergVersion', 'buildEnvironment', 'theme', 'plugins' ), 'dependency lock' );
		if ( 1 !== ( $lock['formatVersion'] ?? null ) ) {
			throw new \InvalidArgumentException( 'The dependency lock must declare formatVersion 1.' );
		}
		$normalized = array( 'formatVersion' => 1 );
		foreach ( array( 'wordpressVersion', 'phpVersion', 'staticbergVersion', 'buildEnvironment' ) as $field ) {
			$value = $lock[ $field ] ?? null;
			// Reject range operators and separators so lock values remain exact versions/identifiers.
			if ( ! is_string( $value ) || '' === trim( $value ) || preg_match( '/[\s^~*<>|,]/', $value ) ) {
				throw new \InvalidArgumentException( sprintf( 'The dependency lock field "%s" must be a non-empty exact value.', $field ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Field name is fixed by the lock schema.
			}
			$normalized[ $field ] = $value;
		}
		if ( isset( $lock['theme'] ) ) {
			if ( ! is_array( $lock['theme'] ) || array_is_list( $lock['theme'] ) ) {
				throw new \InvalidArgumentException( 'The resolved theme lock must be an object.' );
			}
			$this->assert_keys( $lock['theme'], array( 'slug', 'version', 'commit' ), 'theme lock' );
			// Slugs are portable directory names: lowercase alphanumerics separated by hyphens.
			if ( ! isset( $lock['theme']['slug'], $lock['theme']['version'] ) || ! is_string( $lock['theme']['slug'] ) || ! preg_match( '/^[a-z0-9][a-z0-9-]*$/', $lock['theme']['slug'] ) ) {
				throw new \InvalidArgumentException( 'A resolved theme requires a valid slug and exact version.' );
			}
			$this->assert_exact_value( $lock['theme']['version'], 'theme.version' );
			$theme = array(
				'slug'    => $lock['theme']['slug'],
				'version' => $lock['theme']['version'],
			);
			if ( isset( $lock['theme']['commit'] ) ) {
				// Accept only hexadecimal Git object IDs from 7 through 64 characters.
				if ( ! is_string( $lock['theme']['commit'] ) || ! preg_match( '/^[0-9a-f]{7,64}$/i', $lock['theme']['commit'] ) ) {
					throw new \InvalidArgumentException( 'A resolved theme commit must be a hexadecimal Git object ID.' );
				}
				$theme['commit'] = strtolower( $lock['theme']['commit'] );
			}
			$normalized['theme'] = $theme;
		}
		$plugins = $lock['plugins'] ?? array();
		if ( ! is_array( $plugins ) || ! array_is_list( $plugins ) ) {
			throw new \InvalidArgumentException( 'The resolved plugin lock must be a list.' );
		}
		$seen = array();
		foreach ( $plugins as $plugin ) {
			if ( ! is_array( $plugin ) || array_is_list( $plugin ) ) {
				throw new \InvalidArgumentException( 'Each resolved plugin must be an object.' );
			}
			$this->assert_keys( $plugin, array( 'slug', 'version' ), 'plugin lock' );
			// Plugin slugs use the same portable lowercase directory-name syntax as theme slugs.
			if ( ! isset( $plugin['slug'], $plugin['version'] ) || ! is_string( $plugin['slug'] ) || ! preg_match( '/^[a-z0-9][a-z0-9-]*$/', $plugin['slug'] ) ) {
				throw new \InvalidArgumentException( 'Each resolved plugin requires a valid slug and exact version.' );
			}
			$this->assert_exact_value( $plugin['version'], sprintf( 'plugin "%s" version', $plugin['slug'] ) );
			if ( isset( $seen[ $plugin['slug'] ] ) ) {
				throw new \InvalidArgumentException( 'Resolved plugin slugs must be unique.' );
			}
			$seen[ $plugin['slug'] ] = true;
			$normalized['plugins'][] = array(
				'slug'    => $plugin['slug'],
				'version' => $plugin['version'],
			);
		}
		if ( ! isset( $normalized['plugins'] ) ) {
			$normalized['plugins'] = array();
		}
		usort( $normalized['plugins'], static fn( array $left, array $right ): int => strcmp( $left['slug'], $right['slug'] ) );
		return $normalized;
	}

	/**
	 * Serializes a validated lock with deterministic plugin ordering.
	 *
	 * @param array<string, mixed> $lock Dependency lock document.
	 * @return string JSON document.
	 * @throws \InvalidArgumentException When validation or JSON encoding fails.
	 */
	public function serialize( array $lock ): string {
		$validated = $this->validate( $lock );
		try {
			return json_encode( $validated, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n"; // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Keep standalone source validation independent from WordPress bootstrap.
		} catch ( \JsonException $exception ) {
			throw new \InvalidArgumentException( 'The dependency lock cannot be serialized as JSON.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve encoder details internally; source diagnostics display the safe message.
		}
	}

	/**
	 * Rejects unknown object keys.
	 *
	 * @param array<string, mixed> $value Candidate object.
	 * @param string[]             $allowed Allowed keys.
	 * @param string               $label Object label for diagnostics.
	 * @throws \InvalidArgumentException When an unknown key is present.
	 */
	private function assert_keys( array $value, array $allowed, string $label ): void {
		$unknown = array_diff( array_keys( $value ), $allowed );
		if ( array() !== $unknown ) {
			throw new \InvalidArgumentException( sprintf( 'The %s contains unsupported fields.', $label ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Label is fixed by schema callers.
		}
	}

	/**
	 * Requires an exact, non-range version value.
	 *
	 * @param mixed  $value Candidate exact version.
	 * @param string $label Field path for diagnostics.
	 * @throws \InvalidArgumentException When the version is not exact.
	 */
	private function assert_exact_value( mixed $value, string $label ): void {
		// Reject range operators and separators so a lock cannot encode a version constraint.
		if ( ! is_string( $value ) || '' === trim( $value ) || preg_match( '/[\s^~*<>|,]/', $value ) ) {
			throw new \InvalidArgumentException( sprintf( 'The dependency lock field "%s" must be an exact non-empty value.', $label ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Label is a fixed schema path or validated slug.
		}
	}
}
