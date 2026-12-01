<?php

namespace Ariadne\BackupRestore;

/**
 * Estado de operaciones fuera de la BD.
 *
 * Es deliberadamente un archivo: durante un restore la base de datos se
 * sustituye, así que guardar el estado en una opción de WordPress perdería
 * el punto de reanudación a mitad del proceso.
 */
final class StateStore {

	use Singleton;

	const PHASES = array(
		'init',
		'preflight',
		'preserve',
		'sql',
		'prefix',
		'users',
		'urls',
		'files',
		'verify',
		'done',
		'cleanup',
	);

	/**
	 * @return string
	 */
	private function dir() {
		return ariadne_plugin()->private_dir() . '/state';
	}

	/**
	 * @param string $operation_id
	 * @return string
	 */
	private function file( $operation_id ) {
		return $this->dir() . '/' . sanitize_key( $operation_id ) . '.json';
	}

	/**
	 * @return string
	 */
	public function new_operation_id() {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * @param string $operation_id
	 * @param array  $data
	 * @return bool
	 */
	public function create( $operation_id, array $data ) {
		$default = array(
			'id'          => $operation_id,
			'token'       => bin2hex( random_bytes( 16 ) ),
			'phase'       => 'init',
			'offset'      => 0,
			'total'       => 0,
			'created_at'  => current_time( 'c' ),
			'updated_at'  => current_time( 'c' ),
			'error'       => null,
			'options'     => array(),
			'progress'    => array(),
		);

		return false !== file_put_contents(
			$this->file( $operation_id ),
			wp_json_encode( array_merge( $default, $data ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ),
			LOCK_EX
		);
	}

	/**
	 * Todos los estados guardados, indexados por id. Se usa para detectar
	 * operaciones huérfanas al limpiar exportaciones.
	 *
	 * @return array
	 */
	public function all() {
		$out = array();
		foreach ( glob( $this->dir() . '/*.json' ) as $file ) {
			$data = json_decode( (string) file_get_contents( $file ), true );
			if ( is_array( $data ) && ! empty( $data['id'] ) ) {
				$out[ (string) $data['id'] ] = $data;
			}
		}
		return $out;
	}

	/**
	 * @param string $operation_id
	 * @return array|null
	 */
	public function get( $operation_id ) {
		$file = $this->file( $operation_id );
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$data = json_decode( file_get_contents( $file ), true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * @param string $operation_id
	 * @param array  $changes
	 * @return array|null
	 */
	public function update( $operation_id, array $changes ) {
		$state = $this->get( $operation_id );
		if ( null === $state ) {
			return null;
		}
		$state = array_merge( $state, $changes );
		$state['updated_at'] = current_time( 'c' );

		file_put_contents(
			$this->file( $operation_id ),
			wp_json_encode( $state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ),
			LOCK_EX
		);

		return $state;
	}

	/**
	 * @param string $operation_id
	 * @return bool
	 */
	public function delete( $operation_id ) {
		$file = $this->file( $operation_id );
		return is_file( $file ) ? unlink( $file ) : true;
	}

	/**
	 * @param string $operation_id
	 * @param string $message
	 * @return void
	 */
	public function log( $operation_id, $message ) {
		$line = sprintf( "[%s] %s: %s\n", current_time( 'c' ), $operation_id, $message );
		file_put_contents(
			ariadne_plugin()->private_dir() . '/logs/' . sanitize_key( $operation_id ) . '.log',
			$line,
			FILE_APPEND | LOCK_EX
		);
	}
}
