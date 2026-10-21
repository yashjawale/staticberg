<?php
/**
 * Shared singleton lifecycle for plugin services and controllers.
 *
 * @package Staticberg\Traits
 */

namespace Staticberg\Traits;

/**
 * Provides one instance per using class.
 */
trait Singleton {
	/**
	 * Instances indexed by the consuming class name.
	 *
	 * @var array<class-string, static>
	 */
	private static array $instances = array();

	/**
	 * Gets the singleton instance.
	 *
	 * @return static
	 */
	public static function get_instance(): static {
		$class = static::class;

		if ( ! isset( self::$instances[ $class ] ) ) {
			self::$instances[ $class ] = new static();
		}

		return self::$instances[ $class ];
	}

	/**
	 * Prevents direct construction.
	 */
	private function __construct() {}

	/**
	 * Prevents cloning singleton instances.
	 */
	private function __clone() {}

	/**
	 * Prevents singleton unserialization.
	 *
	 * @throws \LogicException Always, because singleton instances cannot be unserialized.
	 */
	final public function __wakeup(): void {
		throw new \LogicException( 'Singleton instances cannot be unserialized.' );
	}
}
