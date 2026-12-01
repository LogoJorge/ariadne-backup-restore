<?php

namespace Ariadne\BackupRestore;

/**
 * Construye y valida manifest.json / restore-plan.json.
 */
final class Manifest {

	use Singleton;

	/**
	 * @param array $options
	 * @return array
	 */
	public function build( array $options ) {
		global $wpdb;

		$url_pairs = array();
		foreach ( preg_split( '/\r?\n/', (string) ( $options['url_pairs'] ?? '' ) ) as $line ) {
			$line = trim( $line );
			if ( '' === $line || false === strpos( $line, '|' ) ) {
				continue;
			}
			list( $old, $new ) = array_map( 'trim', explode( '|', $line, 2 ) );
			if ( '' !== $old && '' !== $new ) {
				$url_pairs[] = array( 'from' => $old, 'to' => $new );
			}
		}

		$tables = array();
		foreach ( $wpdb->get_col( 'SHOW TABLES' ) as $table ) {
			$tables[] = array(
				'name' => $table,
				'rows' => null,
			);
		}

		return array(
			'format_version'       => ARIADNE_FORMAT_VERSION,
			'engine_version'       => ARIADNE_VERSION,
			'created_at'           => current_time( 'c' ),
			// Ambas direcciones se guardan: `home` y `siteurl` pueden diferir
			// (WordPress instalado en subcarpeta). En destino se genera un par
			// para cada una; no se guarda nunca la URL de destino.
			'source_site_url'      => home_url(),
			'source_admin_url'     => site_url(),
			'source_prefix'        => $wpdb->prefix,
			'url_pairs'            => $url_pairs,
			'wp_version'           => get_bloginfo( 'version' ),
			'php_version'          => PHP_VERSION,
			'tables'               => $tables,
			'included'             => array(
				'database'    => ! empty( $options['include_db'] ),
				'themes'      => ! empty( $options['include_themes'] ),
				'plugins'     => array_values( (array) ( $options['plugins'] ?? array() ) ),
				'mu_plugins'  => ! empty( $options['include_mu_plugins'] ),
				'uploads'     => ! empty( $options['include_uploads'] ),
			),
			'excluded_tables'      => array_values( (array) ( $options['excluded_tables'] ?? array() ) ),
			'user_strategy_default'=> 'replace',
		);
	}

	/**
	 * @param string $manifest_file
	 * @return true|\WP_Error
	 */
	public function validate_file( $manifest_file ) {
		if ( ! is_readable( $manifest_file ) ) {
			return new \WP_Error( 'ariadne_no_manifest', __( 'No se encontró manifest.json.', 'ariadne-backup-restore' ) );
		}
		$data = json_decode( file_get_contents( $manifest_file ), true );
		if ( ! is_array( $data ) ) {
			return new \WP_Error( 'ariadne_bad_manifest', __( 'manifest.json no es válido.', 'ariadne-backup-restore' ) );
		}
		if ( ARIADNE_FORMAT_VERSION !== (string) ( $data['format_version'] ?? '' ) ) {
			return new \WP_Error( 'ariadne_format', __( 'Formato de paquete no soportado.', 'ariadne-backup-restore' ) );
		}
		return true;
	}
}
