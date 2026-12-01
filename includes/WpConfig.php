<?php

namespace Ariadne\BackupRestore;

/**
 * Sincroniza $table_prefix de wp-config.php con el prefijo elegido al
 * restaurar. Siempre deja una copia del archivo original en el directorio
 * privado para poder revertirlo.
 */
final class WpConfig {

	use Singleton;

	/**
	 * @return string Ruta absoluta a wp-config.php, o cadena vacía.
	 */
	public function path() {
		$candidates = array(
			ABSPATH . 'wp-config.php',
			dirname( ABSPATH ) . '/wp-config.php',
		);

		foreach ( $candidates as $candidate ) {
			if ( is_file( $candidate ) && is_readable( $candidate ) ) {
				return $candidate;
			}
		}

		return '';
	}

	/**
	 * Prefijo que WordPress está usando en este momento.
	 *
	 * @return string
	 */
	public function current_prefix() {
		global $wpdb;
		return (string) $wpdb->prefix;
	}

	/**
	 * Cambia $table_prefix al prefijo destino.
	 *
	 * @param string      $target
	 * @param string|null $expected_current Prefijo que se esperaba encontrar.
	 * @return array|\WP_Error
	 */
	public function sync( $target, $expected_current = null ) {
		if ( ! PrefixMapper::instance()->valid_prefix( $target ) ) {
			return new \WP_Error( 'ariadne_bad_prefix', __( 'El prefijo destino no es válido.', 'ariadne-backup-restore' ) );
		}

		$path = $this->path();
		if ( '' === $path ) {
			return new \WP_Error( 'ariadne_config_missing', __( 'No se encontró wp-config.php; cambia $table_prefix a mano.', 'ariadne-backup-restore' ) );
		}
		if ( ! is_writable( $path ) ) {
			return new \WP_Error( 'ariadne_config_readonly', __( 'wp-config.php no es escribible; cambia $table_prefix a mano.', 'ariadne-backup-restore' ) );
		}

		$content = (string) file_get_contents( $path );
		$matched = array();
		$pattern = '/(\$table_prefix\s*=\s*)([\'"])([^\'"]*)\2(\s*;)/';
		if ( 1 !== preg_match( $pattern, $content, $matched ) ) {
			return new \WP_Error( 'ariadne_config_pattern', __( 'No se encontró la línea $table_prefix en wp-config.php; cambia el prefijo a mano.', 'ariadne-backup-restore' ) );
		}

		$current = (string) $matched[3];
		if ( null !== $expected_current && '' !== (string) $expected_current && $current !== (string) $expected_current ) {
			return new \WP_Error(
				'ariadne_config_mismatch',
				sprintf(
					/* translators: 1: prefix found in wp-config.php, 2: prefix expected */
					__( 'wp-config.php dice %1$s pero se esperaba %2$s. No se cambió nada.', 'ariadne-backup-restore' ),
					$current,
					(string) $expected_current
				)
			);
		}

		if ( $current === $target ) {
			return array(
				'changed' => false,
				'path'    => $path,
				'current' => $current,
			);
		}

		$backup = $this->backup_path();
		if ( ! copy( $path, $backup ) ) {
			return new \WP_Error( 'ariadne_config_backup', __( 'No se pudo copiar wp-config.php antes de cambiar el prefijo.', 'ariadne-backup-restore' ) );
		}

		$updated = preg_replace_callback(
			$pattern,
			function ( $m ) use ( $target ) {
				return $m[1] . $m[2] . $target . $m[2] . $m[4];
			},
			$content,
			1
		);

		if ( null === $updated || false === @file_put_contents( $path, $updated, LOCK_EX ) ) {
			@copy( $backup, $path );
			return new \WP_Error( 'ariadne_config_write', __( 'No se pudo escribir wp-config.php; se restauró la copia.', 'ariadne-backup-restore' ) );
		}

		$verify = array();
		if ( 1 !== preg_match( $pattern, (string) file_get_contents( $path ), $verify ) || $verify[3] !== $target ) {
			@copy( $backup, $path );
			return new \WP_Error( 'ariadne_config_verify', __( 'La verificación del prefijo falló; se restauró la copia de wp-config.php.', 'ariadne-backup-restore' ) );
		}

		return array(
			'changed' => true,
			'path'    => $path,
			'backup'  => $backup,
			'current' => $current,
			'target'  => $target,
		);
	}

	/**
	 * Devuelve wp-config.php a una copia creada por sync().
	 *
	 * @param string $backup
	 * @return true|\WP_Error
	 */
	public function restore_backup( $backup ) {
		$backup = (string) $backup;
		if ( '' === $backup || ! is_file( $backup ) || ! is_readable( $backup ) ) {
			return new \WP_Error( 'ariadne_config_no_backup', __( 'No se encontró la copia de wp-config.php.', 'ariadne-backup-restore' ) );
		}

		$path = $this->path();
		if ( '' === $path || ! is_writable( $path ) ) {
			return new \WP_Error( 'ariadne_config_readonly', __( 'wp-config.php no es escribible; restaura la copia a mano.', 'ariadne-backup-restore' ) );
		}

		if ( ! copy( $backup, $path ) ) {
			return new \WP_Error( 'ariadne_config_restore', __( 'No se pudo restaurar la copia de wp-config.php.', 'ariadne-backup-restore' ) );
		}

		return true;
	}

	/**
	 * @return string
	 */
	private function backup_path() {
		$base = ariadne_plugin()->private_dir() . '/wp-config.php.ariadne-bak-' . gmdate( 'Ymd-His' );
		$path = $base;
		$n    = 2;
		while ( is_file( $path ) ) {
			$path = $base . '-' . $n;
			$n++;
		}
		return $path;
	}
}
