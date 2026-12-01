<?php

namespace Ariadne\BackupRestore;

/**
 * Fachada de exportación. Expone el proceso por fases para poder mostrar
 * progreso real desde el panel, sin bloquear una única petición AJAX.
 */
final class BackupEngine {

	use Singleton;

	/**
	 * @param array $options
	 * @return string
	 */
	public function start( array $options ) {
		return PackageBuilder::instance()->start( $options );
	}

	/**
	 * @param string $operation_id
	 * @return array
	 */
	public function step( $operation_id ) {
		return PackageBuilder::instance()->step( $operation_id );
	}

	/**
	 * Generación completa en una sola llamada. Se mantiene como atajo para
	 * herramientas y pruebas; la interfaz usa start()/step().
	 *
	 * @param array $options
	 * @return array
	 */
	public function create( array $options ) {
		return PackageBuilder::instance()->build( $options );
	}
}
