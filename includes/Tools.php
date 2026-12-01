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
		echo esc_html__( 'Ariadne Backup & Restore 0.1: versión de pruebas. Genera un .wpbk real y lo restaura desde el backend. Úsalo primero en sitios pequeños antes de aplicarlo a sitios importantes.', 'ariadne-backup-restore' );
		echo '</p></div>';
	}

	/**
	 * Fecha y hora legibles en la zona horaria del sitio, para mostrarlas en
	 * el resultado de exportación y en el preflight de restauración.
	 *
	 * @param string $value
	 * @return string
	 */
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
