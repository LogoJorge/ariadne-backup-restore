<?php

namespace Ariadne\BackupRestore;

/**
 * Utilidades transversales y avisos del esqueleto.
 */
final class Tools {

	use Singleton;

	public function register() {
		add_action( 'admin_notices', array( $this, 'notice_skeleton' ) );
	}

	public function notice_skeleton() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, 'ariadne' ) ) {
			return;
		}

		echo '<div class="notice notice-info is-dismissible"><p>';
		echo esc_html__( 'Ariadne Backup & Restore: genera un paquete .wpbk real y lo restaura desde el backend. Úsalo primero en sitios pequeños antes de aplicarlo a sitios importantes.', 'ariadne-backup-restore' );
		echo '</p></div>';
	}

	/**
	 * Fecha y hora legibles en la zona horaria del sitio, para mostrarlas en
	 * el resultado de exportación y en el preflight de restauración.
	 *
	 * @param string $value
	 * @return string
	 */
	/**
	 * Borra un directorio y su contenido de forma recursiva.
	 *
	 * @param string $dir
	 * @return void
	 */
	public static function remove_tree( $dir ) {
		if ( '' === (string) $dir || ! is_dir( $dir ) ) {
			return;
		}
		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ( $iterator as $item ) {
				if ( $item->isDir() && ! $item->isLink() ) {
					@rmdir( $item->getPathname() );
				} else {
					@unlink( $item->getPathname() );
				}
			}
		} catch ( \Throwable $e ) {
			// Si el directorio ya no existe o no se puede recorrer, se intenta
			// el rmdir final igualmente sin lanzar un fatal.
		}
		@rmdir( $dir );
	}

	public function format_datetime( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return __( 'Fecha desconocida', 'ariadne-backup-restore' );
		}
		$timestamp = strtotime( $value );
		if ( false === $timestamp ) {
			return $value;
		}
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}
}
