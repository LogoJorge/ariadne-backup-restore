<?php

namespace Ariadne\BackupRestore;

/**
 * Acceso único a los servicios del plugin.
 */
trait Singleton {

	/**
	 * @return static
	 */
	public static function instance() {
		static $instances = array();
		$class = static::class;
		if ( ! isset( $instances[ $class ] ) ) {
			$instances[ $class ] = new $class();
		}
		return $instances[ $class ];
	}
}
