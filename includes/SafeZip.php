<?php

namespace Ariadne\BackupRestore;

/**
 * Extracción segura de paquetes .wpbk.
 *
 * Valida todas las entradas antes de llamar a ZipArchive::extractTo():
 * rechaza rutas con `..`, rutas absolutas (Unix o Windows), nombres con NUL
 * y enlaces simbólicos. Evita que un ZIP manipulado escriba fuera del
 * directorio de trabajo privado.
 */
final class SafeZip {

	/**
	 * @param \ZipArchive $zip
	 * @param string      $dir
	 * @return true|\WP_Error
	 */
	public static function extract( $zip, $dir ) {
		$count = (int) $zip->numFiles;
		for ( $i = 0; $i < $count; $i++ ) {
			$name = (string) $zip->getNameIndex( $i );
			$check = self::validate_name( $name );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
			if ( self::is_symlink( $zip, $i ) ) {
				return new \WP_Error( 'ariadne_zip_symlink', sprintf( __( 'El paquete contiene un enlace simbólico no permitido: %s', 'ariadne-backup-restore' ), $name ) );
			}
		}
		if ( ! $zip->extractTo( $dir ) ) {
			return new \WP_Error( 'ariadne_bad_extract', __( 'No se pudo extraer el paquete.', 'ariadne-backup-restore' ) );
		}
		return true;
	}

	/**
	 * @param string $name
	 * @return true|\WP_Error
	 */
	private static function validate_name( $name ) {
		if ( '' === $name || false !== strpos( $name, "\0" ) ) {
			return new \WP_Error( 'ariadne_zip_name', __( 'El paquete contiene una ruta de archivo inválida.', 'ariadne-backup-restore' ) );
		}
		$normalized = str_replace( '\\', '/', $name );
		if ( '/' === $normalized[0] || preg_match( '/^[A-Za-z]:/', $normalized ) ) {
			return new \WP_Error( 'ariadne_zip_absolute', sprintf( __( 'El paquete contiene una ruta absoluta no permitida: %s', 'ariadne-backup-restore' ), $name ) );
		}
		foreach ( explode( '/', $normalized ) as $part ) {
			if ( '..' === $part ) {
				return new \WP_Error( 'ariadne_zip_traversal', sprintf( __( 'El paquete intenta salir del directorio privado: %s', 'ariadne-backup-restore' ), $name ) );
			}
		}
		return true;
	}

	/**
	 * @param \ZipArchive $zip
	 * @param int         $index
	 * @return bool
	 */
	private static function is_symlink( $zip, $index ) {
		if ( ! method_exists( $zip, 'getExternalAttributesIndex' ) ) {
			return false;
		}
		$opsys = 0;
		$attr  = 0;
		if ( ! $zip->getExternalAttributesIndex( $index, $opsys, $attr ) ) {
			return false;
		}
		if ( defined( 'ZipArchive::OPSYS_UNIX' ) && \ZipArchive::OPSYS_UNIX === $opsys ) {
			return 0120000 === ( ( (int) $attr >> 16 ) & 0170000 );
		}
		return false;
	}
}
